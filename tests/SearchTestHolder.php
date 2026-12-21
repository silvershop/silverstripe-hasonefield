<?php

namespace SilverShop\HasOneField\Tests;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class SearchTestHolder extends DataObject implements TestOnly
{
    private static $table_name = 'HasOneFieldTest_SearchHolder';

    private static $has_one = [
        'Record' => SearchTestRecord::class,
    ];
}
