<?php

/*
|--------------------------------------------------------------------------
| The website dashboard (Admin > Dashboard)
|--------------------------------------------------------------------------
*/

return [
    // What one returned parcel costs the shop, in taka (delivery out and back). Used for "Money lost on returns".
    'return_cost' => max(0, (int) env('DASHBOARD_RETURN_COST', 100)),
];
