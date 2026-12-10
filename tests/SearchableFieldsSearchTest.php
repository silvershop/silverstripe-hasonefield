<?php

namespace SilverShop\HasOneField\Tests;

use SilverShop\HasOneField\HasOneAddExistingAutoCompleter;
use SilverShop\HasOneField\HasOneButtonField;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Dev\SapphireTest;

/**
 * Regression coverage for silvershop/silverstripe-hasonefield#82: custom-named
 * entries in $searchable_fields (a match_any alias with no database column, or a
 * non-text field) used to blow up the add-existing autocompleter search with
 * "Call to a member function setValue()/RAW() on null" or a date-parse error.
 */
class SearchableFieldsSearchTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        SearchTestRecord::class,
        SearchTestHolder::class,
    ];

    private function search(string $term): array
    {
        $holder = SearchTestHolder::create();
        $holder->write();

        $field = HasOneButtonField::create($holder, 'Record');
        $autocompleter = $field->getConfig()->getComponentByType(HasOneAddExistingAutoCompleter::class);
        $this->assertInstanceOf(HasOneAddExistingAutoCompleter::class, $autocompleter);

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
}
