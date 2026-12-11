<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Storage Disk
    |--------------------------------------------------------------------------
    |
    | Filesystem disk (see config/filesystems.php) that holds uploaded files.
    | It must be private: files are never served directly by the web server.
    |
    */

    'disk' => env('DOCUMENTS_DISK', 'documents'),

    /*
    |--------------------------------------------------------------------------
    | Upload Limits
    |--------------------------------------------------------------------------
    |
    | "upload_max_bytes" is the single source of truth for the upload size
    | limit. PHP and the HTTP server limits are derived from it at container
    | start. DOCX limits protect against zip bombs.
    |
    */

    'upload_max_bytes' => (int) env('UPLOAD_MAX_BYTES', 10 * 1024 * 1024),

    'upload_rate_limit_per_minute' => (int) env('UPLOAD_RATE_LIMIT_PER_MINUTE', 30),

    'delete_rate_limit_per_minute' => (int) env('DELETE_RATE_LIMIT_PER_MINUTE', 60),

    'docx_max_entries' => (int) env('DOCX_MAX_ENTRIES', 1000),

    'docx_max_uncompressed_bytes' => (int) env('DOCX_MAX_UNCOMPRESSED_BYTES', 100 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Retention and Batching
    |--------------------------------------------------------------------------
    |
    | Seconds a document stays available after upload, the page size of the
    | listing, and the number of rows handled per cleanup / outbox run.
    |
    */

    'retention_seconds' => (int) env('FILE_RETENTION_SECONDS', 86400),

    'per_page' => (int) env('DOCUMENTS_PER_PAGE', 10),

    'cleanup_batch_size' => (int) env('CLEANUP_BATCH_SIZE', 100),

    'outbox_batch_size' => (int) env('OUTBOX_BATCH_SIZE', 100),

    /*
    |--------------------------------------------------------------------------
    | Cleanup Time Budget
    |--------------------------------------------------------------------------
    |
    | Seconds one cleanup run keeps claiming batches of expired documents. It
    | stays below the one minute schedule interval and the 10 minute overlap
    | mutex. 0 means a single batch per run.
    |
    */

    'cleanup_time_budget_seconds' => (int) env('CLEANUP_TIME_BUDGET_SECONDS', 45),

    /*
    |--------------------------------------------------------------------------
    | Testing Endpoints
    |--------------------------------------------------------------------------
    |
    | Enables the /_testing/* routes (staging only). They are additionally
    | never registered when the application runs in the production environment.
    |
    */

    'testing_endpoints' => (bool) env('TESTING_ENDPOINTS_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Notification Recipient
    |--------------------------------------------------------------------------
    |
    | Address that receives the "document deleted" email.
    |
    */

    'notification_email' => env('NOTIFICATION_EMAIL'),

];
