<?php

use Makermind\Erd4dev\Http\Middleware\AuthorizeErd;

return [
    'domain' => null,
    // Define Gate::define('erd.access', ...) in the host application.
    // This is a shared administrative workspace, not per-user storage.
    'middleware' => ['web', AuthorizeErd::class],
    'ad_hoc_import' => env('ERD_AD_HOC_IMPORT', false),
    // null: use the host default connection; an array exposes only these configured names.
    'import_connections' => null,
    'table' => 'erd_diagrams',
    // Initial DOM nodes per animation frame. Set to 0 for a single render.
    'node_render_batch_size' => 2,
];
