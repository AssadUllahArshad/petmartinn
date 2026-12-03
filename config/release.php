<?php

$releaseFlag = static fn (string $key): string => (($_ENV[$key] ?? $_SERVER[$key] ?? getenv($key)) === 'true') ? 'true' : 'false';

return [
    'SITE_URL' => env('SITE_URL'),
    'PUBLIC_RELEASE_ENABLED' => $releaseFlag('PUBLIC_RELEASE_ENABLED'),
    'PUBLIC_INDEX_ENABLED' => $releaseFlag('PUBLIC_INDEX_ENABLED'),
    'PUBLIC_SITEMAP_ENABLED' => $releaseFlag('PUBLIC_SITEMAP_ENABLED'),
];
