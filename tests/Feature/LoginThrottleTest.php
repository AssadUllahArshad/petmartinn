<?php

namespace Tests\Feature;

use App\Domain\Auth\LoginThrottle;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_ninth_attempt_is_rejected_using_a_shared_hashed_email_counter(): void
    {
        $email = 'throttle-test@example.invalid';
        $throttle = app(LoginThrottle::class);

        for ($attempt = 1; $attempt <= 8; $attempt++) {
            $this->assertTrue($throttle->allow($email));
        }
        $this->assertFalse($throttle->allow($email));
        $this->assertDatabaseHas('RateLimit', ['key' => hash('sha256', 'login:'.$email), 'count' => 9]);
        $this->assertDatabaseMissing('RateLimit', ['key' => $email]);
    }

    public function test_an_expired_counter_restarts_at_one(): void
    {
        $email = 'expired-throttle@example.invalid';
        DB::table('RateLimit')->insert(['key' => hash('sha256', 'login:'.$email), 'count' => 42, 'expiresAt' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '1 day'")]);

        $this->assertTrue(app(LoginThrottle::class)->allow($email));
        $this->assertDatabaseHas('RateLimit', ['key' => hash('sha256', 'login:'.$email), 'count' => 1]);
    }
}
