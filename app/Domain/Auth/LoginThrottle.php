<?php

namespace App\Domain\Auth;

use Illuminate\Support\Facades\DB;

class LoginThrottle
{
    public function allow(string $email): bool
    {
        $key = hash('sha256', 'login:'.$email);
        // Atomic update handles simultaneous failures and expiry without per-process counters.
        $row = DB::selectOne('INSERT INTO "RateLimit" (key, count, "expiresAt") VALUES (?, 1, CURRENT_TIMESTAMP + INTERVAL \'900 seconds\') ON CONFLICT (key) DO UPDATE SET count = CASE WHEN "RateLimit"."expiresAt" < CURRENT_TIMESTAMP THEN 1 ELSE "RateLimit".count + 1 END, "expiresAt" = CASE WHEN "RateLimit"."expiresAt" < CURRENT_TIMESTAMP THEN CURRENT_TIMESTAMP + INTERVAL \'900 seconds\' ELSE "RateLimit"."expiresAt" END RETURNING count', [$key]);

        return $row->count <= 8;
    }
}
