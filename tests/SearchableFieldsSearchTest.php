<?php

namespace SilverShop\HasOneField\Tests;

use SilverShop\HasOneField\HasOneAddExistingAutoCompleter;
use SilverShop\HasOneField\HasOneButtonField;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * Regression coverage for silvershop/silverstripe-hasonefield#82: custom-named
 * entries in $searchable_fields (a match_any alias with no database column) used to
 * blow up the add-existing autocompleter search with "Call to a member function
 * setValue()/RAW() on null", and a range filter on a date with a date-parse error.
 * Number and date columns must stay searchable.
 */
class SearchableFieldsSearchTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        SearchTestRecord::class,
        SearchTestHolder::class,
    ];

    /**
     * @param array<string>|null $searchFields Passed to setSearchFields() when given
     * @return array<string>
     */
    private function search(string $term, ?array $searchFields = null): array
    {
        $holder = SearchTestHolder::create();
        $holder->write();

        $field = HasOneButtonField::create($holder, 'Record');
        $autocompleter = $field->getConfig()->getComponentByType(HasOneAddExistingAutoCompleter::class);
        $this->assertInstanceOf(HasOneAddExistingAutoCompleter::class, $autocompleter);
        if ($searchFields !== null) {
            $autocompleter->setSearchFields($searchFields);
        }

        $request = new HTTPRequest('GET', 'search', ['gridfield_relationsearch' => $term]);
        $response = $autocompleter->doSearch($field, $request);
        $this->assertSame(200, $response->getStatusCode());

        return array_column(json_decode($response->getBody(), true) ?? [], 'label');
    }

    public function testMatchAnyDateFieldDoesNotError(): void
    {
        $this->logInWithPermission('ADMIN');

        $apple = SearchTestRecord::create(['Title' => 'Apple']);
        $apple->write();
        SearchTestRecord::create(['Title' => 'Banana'])->write();

        // DateRange is a match_any alias over two Date columns; previously this threw.
        $labels = $this->search('App');
        $this->assertContains('Apple', $labels, 'Should still match the real Title field');
        $this->assertNotContains('Banana', $labels);
    }

    public function testMatchAnyTextFieldsAreSearched(): void
    {
        $this->logInWithPermission('ADMIN');

        $record = SearchTestRecord::create([
            'Title' => 'Unrelated',
            'FirstName' => 'Ada',
            'Surname' => 'Zephyr',
        ]);
        $record->write();

        // "Zep" matches neither Title nor FirstName; only the Surname leg of the
        // PersonName match_any alias can match it.
        $labels = $this->search('Zep');
        $this->assertContains('Unrelated', $labels, 'match_any should search its underlying text fields');
    }

    public function testRelationFieldSearchStillWorks(): void
    {
        $this->logInWithPermission('ADMIN');

        $parent = SearchTestRecord::create(['Title' => 'Mango']);
        $parent->write();

        $child = SearchTestRecord::create(['Title' => 'ChildRecord']);
        $child->ParentID = $parent->ID;
        $child->write();

        // "Man" does not match the child's own Title; it only reaches the child
        // through the Parent.Title relation search field.
        $labels = $this->search('Man');
        $this->assertContains('ChildRecord', $labels, 'Dot-notation relation fields must still be searchable');
    }

    /**
     * @param array<int|string, mixed> $searchableFields
     */
    private function setSearchableFields(array $searchableFields): void
    {
        Config::modify()->set(SearchTestRecord::class, 'searchable_fields', $searchableFields);
    }

    private function createInvoice(): SearchTestRecord
    {
        $this->logInWithPermission('ADMIN');
        SearchTestRecord::create(['Title' => 'Other', 'Number' => 999, 'StartDate' => '2020-01-01'])->write();

        $record = SearchTestRecord::create(['Title' => 'Invoice', 'Number' => 20417, 'StartDate' => '2026-12-05']);
        $record->write();
        return $record;
    }

    public function testNumberAndDateFieldsStaySearchable(): void
    {
        $record = $this->createInvoice();
        $this->setSearchableFields(['Title', 'Number', 'StartDate', 'ID']);

        $this->assertSame(['Invoice'], $this->search('204'), 'Number column');
        $this->assertSame(['Invoice'], $this->search('2026-12'), 'Date column');
        $this->assertSame(['Invoice'], $this->search('Inv'), 'Text next to number and date columns');
        $this->assertContains('Invoice', $this->search((string) $record->ID), 'ID column');
    }

    public function testExplicitSearchFieldsAreRespected(): void
    {
        $record = $this->createInvoice();

        $this->assertSame(['Invoice'], $this->search('204', ['Number']));
        $this->assertSame(['Invoice'], $this->search((string) $record->ID, ['ID:ExactMatch']));
        $this->assertSame([], $this->search('Inv', ['Number']), 'Should not search fields that were not asked for');
    }

    public function testMatchAnyNumberFieldIsSearched(): void
    {
        $this->createInvoice();
        $this->setSearchableFields([
            'Title',
            'AnyNumber' => [
                'title' => 'Any number',
                'filter' => 'PartialMatchFilter',
                'match_any' => ['Number'],
            ],
        ]);

        $this->assertSame(['Invoice'], $this->search('041'));
    }

    public function testTextTermWithDateAndRangeFiltersDoesNotError(): void
    {
        $this->createInvoice();
        $this->setSearchableFields([
            'Title',
            'StartDate' => ['filter' => 'ExactMatchFilter'],
            'EndDate' => ['filter' => 'GreaterThanFilter'],
            'Number' => ['filter' => 'GreaterThanOrEqualFilter'],
        ]);

        $this->assertSame(['Invoice'], $this->search('Inv'));
        $this->assertSame(['Invoice'], $this->search('2026-12-05'), 'An exact date should still match');
    }

    public function testFallsBackToTitleWhenNoFieldIsUsable(): void
    {
        $this->createInvoice();
        $this->setSearchableFields(['StartDate' => ['filter' => 'GreaterThanFilter']]);

        $this->assertSame(['Invoice'], $this->search('Inv'));
    }
}
