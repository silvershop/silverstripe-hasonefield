<?php

namespace SilverShop\HasOneField;

use SilverStripe\Control\Controller;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\View\SSViewer;
use SilverStripe\Forms\GridField\GridFieldAddExistingAutocompleter;
use SilverStripe\ORM\{ DataList, DataObject };
use SilverStripe\ORM\FieldType\{ DBComposite, DBDate, DBField, DBString, DBTime };
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Convert;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\View\TemplateEngine;
use SilverStripe\View\ViewLayerData;
use LogicException;

/**
 * Class GridFieldHasOneEditButton
 */
class HasOneAddExistingAutoCompleter extends GridFieldAddExistingAutocompleter
{
    /**
     * Filters that compare against a boundary value, which a typed term is not.
     */
    private const RANGE_FILTERS = [
        'GreaterThan',
        'GreaterThanOrEqual',
        'LessThan',
        'LessThanOrEqual',
        'WithinRange',
    ];

    /**
     * Check if a record has been set, if so, don't load the fields
     *
     * @param HasOneButtonField $gridField
     *
     * @return array
     */
    public function getHTMLFragments($gridField)
    {
        if (!$gridField->getRecord()->exists()) {
            return parent::getHTMLFragments($gridField);
        }

        return [
            $this->targetFragment => ""
        ];
    }

    /**
     * Overwrite default add to and inlude redirect
     *
     * @param HasOneButtonField $gridField
     * @param string $actionName Action identifier, see {@link getActions()}.
     * @param array $arguments Arguments relevant for this
     * @param array $data All form data
     */
    public function handleAction(GridField $gridField, $actionName, $arguments, $data)
    {
        if ($actionName == 'addto' && isset($data['relationID']) && $data['relationID']) {
            $parent = $gridField->getParent();
            if (!$parent->isInDB()) {
                return;
            }
            $relation = $gridField->getRelation() . "ID";
            $relationID = (int) $data['relationID'];

            // restrict to the same list the search offers, so a posted ID can't reach other records
            $list = $this->searchList ?: DataList::create($gridField->getModelClass());
            $item = $list->byID($relationID);

            if (empty($parent)) {
                throw ValidationException::create(
                    _t(__CLASS__ . '.ParentNotFound', "Parent record not found")
                );
            }

            if (!$parent->canEdit()) {
                throw ValidationException::create(
                    _t(__CLASS__ . '.EditPermissionsFailure', "No permission to edit record")
                );
            }

            if (empty($item) || !$item->canView()) {
                throw ValidationException::create(
                    _t(__CLASS__ . '.ItemNotFound', "Related record not found")
                );
            }

            // Save this relation to the DB
            $parent->{$relation} = $relationID;
            $parent->write();

            $gridField->State->GridFieldAddRelation = $relationID;
            $gridField->getList()->add($item);

            Controller::curr()->getResponse()->setStatusCode(
                200,
                _t(__CLASS__ . '.Linked', "Linked")
            );
        }
    }

    /**
     * Returns a json array of a search results that can be used by for example Jquery.ui.autosuggestion
     *
     * @param HasOneButtonField $gridField
     * @param HTTPRequest $request
     * @return string
     */
    public function doSearch($gridField, $request)
    {
        $searchStr = $request->getVar('gridfield_relationsearch');
        $dataClass = $gridField->getModelClass();

        if (!is_a($dataClass, DataObject::class, true)) {
            throw new LogicException(__CLASS__ . " must be used with DataObject subclasses. Found '$dataClass'");
        }

        $searchFields = ($this->getSearchFields())
            ? $this->getSearchFields()
            : $this->scaffoldSearchFields($dataClass);
        if (!$searchFields) {
            throw new LogicException(
                sprintf(
                    'HasOneAddExistingAutoCompleter: No searchable fields could be found for class "%s"',
                    $dataClass
                )
            );
        }

        // Resolve match_any aliases down to their real fields and drop the ones a typed
        // term can't be filtered against, which would otherwise throw (see #82).
        $searchFields = $this->resolveSearchFields($dataClass, $searchFields);
        if (!$searchFields) {
            return $this->emptyResponse();
        }

        $params = [];
        foreach ($searchFields as $searchField) {
            $name = (strpos($searchField ?? '', ':') !== false) ? $searchField : "$searchField:StartsWith";
            $params[$name] = $searchStr;
        }

        $results = null;
        if ($this->searchList) {
            // Assume custom sorting, don't apply default sorting
            $results = $this->searchList;
        } else {
            $results = DataList::create($dataClass);
        }

        // Apply baseline filtering and limits which should hold regardless of any customisations
        $results = $results
            ->filterAny($params)
            ->sort(strtok($searchFields[0] ?? '', ':'), 'ASC')
            ->limit($this->getResultsLimit())
            ->toArray();

        $json = [];
        Config::nest();
        SSViewer::config()->set('source_file_comments', false);

        $engine = Injector::inst()->create(TemplateEngine::class);
        foreach ($results as $result) {
            if (!$result->canView()) {
                continue;
            }
            $title = Convert::html2raw(
                $engine->renderString($this->resultsFormat, ViewLayerData::create($result), cache: false)
            );
            $json[] = [
                'label' => $title,
                'value' => $title,
                'id' => $result->ID,
            ];
        }
        Config::unnest();
        $response = HTTPResponse::create(json_encode($json));
        $response->addHeader('Content-Type', 'application/json');
        return $response;
    }

    /**
     * Resolve the configured searchable fields into a list this free-text autocompleter
     * can safely filter on. match_any aliases (virtual field names with no database
     * column of their own) are expanded into the fields they target, and names that
     * don't resolve to a database column are dropped (see #82). Number and date columns
     * stay searchable, except with a filter that makes no sense for a typed term.
     * Dot-notation relation paths are supported. If nothing survives, the conventional
     * Title/Name columns are used.
     *
     * @param class-string<DataObject> $dataClass
     * @param array<string> $searchFields
     * @return array<string>
     */
    protected function resolveSearchFields(string $dataClass, array $searchFields): array
    {
        $spec = Config::forClass($dataClass)->get('searchable_fields') ?? [];

        // Expand match_any aliases into the concrete fields they target.
        $expanded = [];
        foreach ($searchFields as $searchField) {
            [$name, $filter] = array_pad(explode(':', $searchField ?? '', 2), 2, null);
            $fieldSpec = $spec[$name] ?? null;
            if (is_array($fieldSpec) && !empty($fieldSpec['match_any'])) {
                foreach ((array) $fieldSpec['match_any'] as $matchField) {
                    $expanded[] = [$matchField, $filter];
                }
                continue;
            }
            $expanded[] = [$name, $filter];
        }

        // Keep only fields with a database column the typed term can be filtered against.
        $resolved = [];
        foreach ($expanded as [$name, $filter]) {
            $dbField = $this->resolveDbField($dataClass, $name);
            if (!$dbField || $dbField instanceof DBComposite) {
                continue;
            }
            if ($filter !== null && !$dbField instanceof DBString) {
                [$filterName, $modifiers] = array_pad(explode(':', $filter, 2), 2, null);
                // "Greater than" and the like can't be applied to a typed term: a date
                // column throws, a number column matches unrelated records.
                if (in_array($filterName, self::RANGE_FILTERS, true)) {
                    continue;
                }
                // An exact match parses the term as a date, which throws on any other text.
                if ($filterName === 'ExactMatch' && ($dbField instanceof DBDate || $dbField instanceof DBTime)) {
                    $filter = $modifiers === null ? 'StartsWith' : "StartsWith:{$modifiers}";
                }
            }
            $resolved[] = $filter === null ? $name : "{$name}:{$filter}";
        }
        $resolved = array_values(array_unique($resolved));

        // If no field survived (e.g. only date ranges are configured), fall back to the
        // conventional Title/Name columns so search still works.
        if (!$resolved) {
            $singleton = DataObject::singleton($dataClass);
            foreach (['Title', 'Name'] as $fallback) {
                if ($singleton->dbObject($fallback) instanceof DBString) {
                    return [$fallback];
                }
            }
        }

        return $resolved;
    }

    /**
     * Find the database column a (possibly dot-notation relation) field name points to,
     * or null if there is none.
     *
     * @param class-string<DataObject> $dataClass
     */
    protected function resolveDbField(string $dataClass, string $fieldName): ?DBField
    {
        $singleton = DataObject::singleton($dataClass);
        $parts = explode('.', $fieldName);
        $field = array_pop($parts);
        foreach ($parts as $relation) {
            $relationClass = $singleton->getRelationClass($relation);
            if (!$relationClass || !is_a($relationClass, DataObject::class, true)) {
                return null;
            }
            $singleton = DataObject::singleton($relationClass);
        }
        return $singleton->dbObject($field);
    }

    protected function emptyResponse(): HTTPResponse
    {
        $response = HTTPResponse::create(json_encode([]));
        $response->addHeader('Content-Type', 'application/json');
        return $response;
    }
}
