<?php

namespace SilverShop\HasOneField\Tests;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\DateField;
use SilverStripe\ORM\DataObject;

class SearchTestRecord extends DataObject implements TestOnly
{
    private static $table_name = 'HasOneFieldTest_SearchRecord';

    private static $db = [
        'Title' => 'Varchar',
        'FirstName' => 'Varchar',
        'Surname' => 'Varchar',
        'StartDate' => 'Date',
        'EndDate' => 'Date',
        'Number' => 'Int',
    ];

    private static $has_one = [
        'Parent' => SearchTestRecord::class,
    ];

    private static $searchable_fields = [
        'Title',
        'DateRange' => [
            'title' => 'Date range',
            'field' => DateField::class,
            'filter' => 'GreaterThanOrEqualFilter',
            'match_any' => [
                'StartDate',
                'EndDate',
            ],
        ],
        'PersonName' => [
            'title' => 'Name',
            'filter' => 'PartialMatchFilter',
            'match_any' => [
                'FirstName',
                'Surname',
            ],
        ],
        'Parent.Title' => [
            'title' => 'Parent',
            'filter' => 'PartialMatchFilter',
        ],
    ];
}
