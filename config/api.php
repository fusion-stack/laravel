<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Versioning
    |--------------------------------------------------------------------------
    |
    | Date-based versioning is off by default: every request gets the current
    | API. When enabled, clients are pinned to a version and version change
    | classes translate between the latest shape and older shapes.
    |
    */

    'versions' => [
        'enabled' => false,
        'latest' => null,
        'default' => null,
        'changes' => [],
    ],

];
