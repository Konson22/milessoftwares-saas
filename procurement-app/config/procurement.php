<?php

return [
    /*
     * ADR-0044 Phase 4: the key sealed bid prices are encrypted with until
     * the bids are opened. Separate from APP_KEY and kept outside the
     * database, so a database copy alone does not reveal sealed prices.
     * Make one with: php artisan key:generate --show
     * Changing it makes bids sealed under the old key unreadable: keep the
     * old one in PROCUREMENT_SEALING_PREVIOUS_KEYS (comma separated) until
     * those events are opened.
     */
    'sealing_key' => env('PROCUREMENT_SEALING_KEY'),
    'sealing_previous_keys' => array_values(array_filter(explode(',', (string) env('PROCUREMENT_SEALING_PREVIOUS_KEYS', '')))),
];
