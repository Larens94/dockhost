<?php

// panel.php — Panel-wide limits and feature flags (not per-customer site PHP).
//
// exports: none
// used_by: app/Support/PanelDatabaseImportLimits.php
//         app/Http/Requests/ImportDomainDatabaseDumpRequest.php
//         app/Http/Middleware/RequireCriticalPassword.php
// rules:   database_import_max_kilobytes is the app cap; effective limit is min(PHP ini, this cap).
// agent:   composer-2.5-fast | cursor | 2026-10-12 | s_db_import_limits | Panel SQL import upload caps
//          claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_critical | critical_password for destructive actions
// message:

return [

    /*
    |--------------------------------------------------------------------------
    | SQL dump import (Domains → Database tab)
    |--------------------------------------------------------------------------
    |
    | Kilobytes. Capped by upload_max_filesize and post_max_size in the panel container.
    |
    */

    'database_import_max_kilobytes' => (int) env('PANEL_DATABASE_IMPORT_MAX_KB', 102400),

    /*
    |--------------------------------------------------------------------------
    | Password for destructive actions
    |--------------------------------------------------------------------------
    |
    | Asked again on every action that deletes sites or overwrites databases.
    | Empty: those actions are refused. Set it only in the panel environment on Dokploy.
    |
    */

    'critical_password' => trim((string) env('PANEL_CRITICAL_PASSWORD', '')),

];
