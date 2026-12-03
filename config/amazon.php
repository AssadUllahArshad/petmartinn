<?php

return [
    'scheduled_refresh_enabled' => env('AMAZON_SCHEDULED_REFRESH_ENABLED', false),
    'sync_admin_id' => env('AMAZON_SYNC_ADMIN_ID'),
    'mock' => env('AMAZON_USE_MOCK_DATA', false),
    'analysis_approved' => env('AMAZON_ANALYSIS_APPROVED', false),
    'credential_id' => env('AMAZON_CREATOR_CREDENTIAL_ID', ''),
    'credential_secret' => env('AMAZON_CREATOR_CREDENTIAL_SECRET', ''),
    'version' => env('AMAZON_CREATOR_CREDENTIAL_VERSION', ''),
    'partner_tag' => env('AMAZON_PARTNER_TAG', ''),
    'marketplace' => env('AMAZON_MARKETPLACE', 'www.amazon.com'),
    'marketplaces' => ['www.amazon.com', 'www.amazon.co.uk', 'www.amazon.ca', 'www.amazon.de', 'www.amazon.fr', 'www.amazon.it', 'www.amazon.es', 'www.amazon.co.jp', 'www.amazon.in', 'www.amazon.com.au', 'www.amazon.com.br', 'www.amazon.com.mx', 'www.amazon.nl', 'www.amazon.com.be', 'www.amazon.pl', 'www.amazon.se', 'www.amazon.sg', 'www.amazon.ae', 'www.amazon.sa', 'www.amazon.com.tr', 'www.amazon.eg', 'www.amazon.ie'],
    'token_endpoints' => ['3.1' => 'https://api.amazon.com/auth/o2/token', '3.2' => 'https://api.amazon.co.uk/auth/o2/token', '3.3' => 'https://api.amazon.co.jp/auth/o2/token'],
];
