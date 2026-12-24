<?php

return [
    // Comma-separated login emails that may open the Developer Logs screen. Empty means only the menu manager.
    'emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('DEVELOPER_EMAILS', ''))))),
    'retention_days' => max(1, (int) env('DEVELOPER_LOG_RETENTION_DAYS', 14)),
    'path' => storage_path('logs'),
];
