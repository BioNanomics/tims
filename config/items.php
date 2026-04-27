<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Custom field validation debug logging
    |--------------------------------------------------------------------------
    |
    | When true, logs detailed per-field traces during custom field validation
    | at debug level. Leave false in production to avoid log noise.
    |
    */
    'debug_custom_field_validation' => (bool) env('ITEMS_DEBUG_CUSTOM_FIELD_VALIDATION', false),

    /*
    |--------------------------------------------------------------------------
    | Maximum category hierarchy depth
    |--------------------------------------------------------------------------
    |
    | Prevents infinite loops when building category paths if data has cycles.
    |
    */
    'max_category_depth' => (int) env('ITEMS_MAX_CATEGORY_DEPTH', 20),

];
