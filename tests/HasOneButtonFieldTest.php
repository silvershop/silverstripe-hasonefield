<?php

namespace SilverShop\HasOneField\Tests;

use SilverShop\HasOneField\GridFieldHasOneButtonRow;
use SilverShop\HasOneField\GridFieldHasOneEditButton;
use SilverShop\HasOneField\GridFieldHasOneUnlinkButton;
use SilverShop\HasOneField\GridFieldHasOneViewButton;
use SilverShop\HasOneField\GridFieldSummaryField;
use SilverShop\HasOneField\HasOneAddExistingAutoCompleter;
use SilverStripe\Control\Controller;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverShop\HasOneField\HasOneButtonField;
use SilverStripe\Security\Group;
use SilverStripe\Core\Validation\ValidationException;

class HasOneButtonFieldTest extends SapphireTest
{
    protected static $fixture_file = 'fixtures.yml';

    public function testHasOneButtonField(): void
    {
        $group = $this->objFromFixture(Group::class, 'testGroup');
        $field = HasOneButtonField::create($group, 'Parent');

        $this->assertInstanceOf(Group::class, $field->getRecord());
        $this->assertSame('Parent', $field->getRelation());

        $components = [
            GridFieldHasOneButtonRow::class,
            GridFieldSummaryField::class,
            GridFieldHasOneUnlinkButton::class,
            GridFieldHasOneEditButton::class,
            HasOneAddExistingAutoCompleter::class,
        ];
        foreach ($components as $component) {
            $this->assertInstanceOf($component, $field->getConfig()->getComponentByType($component));
        }

        $field = HasOneButtonField::create($group, 'Parent', null, null, null, false);
        $this->assertNull($field->getConfig()->getComponentByType(
            HasOneAddExistingAutoCompleter::class
        ));
    }

    public function testAddExistingRequiresPermissionToEditParent(): void
    {
        $this->logOut();

        $group = $this->objFromFixture(Group::class, 'testGroup');
        $other = $this->objFromFixture(Group::class, 'testGroup2');
        $field = HasOneButtonField::create($group, 'Parent');
        $autocompleter = $field->getConfig()->getComponentByType(HasOneAddExistingAutoCompleter::class);

        try {
            $autocompleter->handleAction($field, 'addto', [], ['relationID' => $other->ID]);
            $this->fail('Linking a record without edit permission on the parent should fail');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('permission', $e->getMessage());
        }

        $this->assertNotEquals($other->ID, (int) Group::get()->byID($group->ID)->ParentID);
    }

    public function testReadonlyFieldRendersViewButton(): void
    {
        $this->logInWithPermission('ADMIN');

        $group = $this->objFromFixture(Group::class, 'testGroup');
        $parent = $this->objFromFixture(Group::class, 'testGroup2');
        $group->ParentID = $parent->ID;
        $group->write();

        // A read only form (no permission to edit, or a record that needs sudo mode) shows a view button
        $form = Form::create(
            Controller::create(),
            'TestForm',
            FieldList::create([HasOneButtonField::create($group, 'Parent')]),
            FieldList::create()
        );
        $form->setFormAction('/test-form');
        $form->makeReadonly();

        $field = $form->Fields()->dataFieldByName('Parent');
        $viewButton = $field->getConfig()->getComponentByType(GridFieldHasOneViewButton::class);
        $this->assertInstanceOf(GridFieldHasOneViewButton::class, $viewButton);

        // Group needs sudo mode, so the button links to the edit form, where the fields become editable once
        // the password is verified
        $fragments = $viewButton->getHTMLFragments($field);
        $this->assertArrayHasKey('buttons-before-right', $fragments);
        $this->assertStringContainsString('/item/' . $parent->ID . '/edit', $fragments['buttons-before-right']);
    }
}
