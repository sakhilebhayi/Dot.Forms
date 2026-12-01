<?php

// EA-2 (S-27): only the temporary-upload settings are set here; every other Livewire
// setting keeps the package default (top-level keys merge over the package config).
return [
    'temporary_file_upload' => [
        // Never the public disk, whatever FILESYSTEM_DISK says: a half-finished upload
        // must not be reachable from the web.
        'disk' => 'local',
        // 10 MB, the largest a respondent's file may be; the type allow-list is applied
        // again by the form's own rules at submit.
        'rules' => ['required', 'file', 'max:10240'],
        'directory' => 'livewire-tmp',
        // 20 uploads a minute per address (the package default is 60).
        'middleware' => 'throttle:20,1',
        // Previews only for raster pictures: no svg.
        'preview_mimes' => ['png', 'gif', 'jpg', 'jpeg', 'webp'],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],
];
