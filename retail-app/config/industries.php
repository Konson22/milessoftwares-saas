<?php

/*
|--------------------------------------------------------------------------
| The industry this application serves
|--------------------------------------------------------------------------
|
| Retail (PLATFORM_APPLICATION=retail). The shared modules ask
| App\Support\Industry which items its screens and counter handle, and its
| counter's limits.
|
*/

return [

    'retail' => [
        'name' => env('APP_NAME', 'Retail'),
        // Goods on a shop's shelves (Retail module).
        'item_kinds' => ['product'],
        // What one item is called in headings and exports.
        'item_label' => 'Product',
        // The most a member allowed to give discounts (retail.sales.discount)
        // may take off one line at the counter, in percent.
        'max_discount_percent' => (int) env('RETAIL_MAX_DISCOUNT_PERCENT', 20),
    ],

];
