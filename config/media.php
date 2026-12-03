<?php

return ['provider' => env('MEDIA_PROVIDER', 'local'), 'supabase_url' => env('SUPABASE_URL'), 'supabase_key' => env('SUPABASE_SERVICE_ROLE_KEY'), 'bucket' => env('SUPABASE_MEDIA_BUCKET', 'media')];
