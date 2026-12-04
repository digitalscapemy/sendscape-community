<?php

/*
 * Framework defaults, plus the in-chat upload box: show_upload_box renders an
 * MCP App in the AI host's sandboxed iframe (claude.ai, ChatGPT), whose origin
 * we do not control, and it POSTs the file to /upload/{token}/direct. No
 * credentials are sent or accepted there - the single-use token in the path is
 * the capability - so a wildcard origin is safe.
 */
return [
    'paths' => ['api/*', 'sanctum/csrf-cookie', 'upload/*/direct'],
    'allowed_methods' => ['*'],
    'allowed_origins' => ['*'],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
