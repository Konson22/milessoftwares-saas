<?php

return [
    'exports' => [
        // Build large exports during the request instead of after the response (tests, small installs).
        'inline' => (bool) env('FINANCE_EXPORTS_INLINE', false),
        // Rows of a PDF report built while the person waits, and rows in each part of a longer one.
        'pdf_row_limit' => (int) env('FINANCE_PDF_ROW_LIMIT', 3000),
        'pdf_part_rows' => (int) env('FINANCE_PDF_PART_ROWS', 1500),
    ],
];
