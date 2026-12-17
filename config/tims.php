<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The REFINERY
    |--------------------------------------------------------------------------
    |
    | The id of the existing location that acts as The REFINERY hub. Every new
    | location gets a locked trust relationship with it. Leave it unset to
    | skip that step (a warning is logged when a location is created).
    |
    */

    'refinery_location_id' => env('TIMS_REFINERY_LOCATION_ID'),

];
