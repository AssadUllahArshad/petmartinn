<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class BcryptCompatibilityTest extends TestCase
{
    public function test_php_verifies_a_real_bcryptjs_cost_12_test_vector(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/bcryptjs.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringStartsWith('$2b$12$', $fixture['hash']);
        $this->assertTrue(password_verify($fixture['password'], $fixture['hash']));
        $this->assertFalse(password_verify('incorrect-password', $fixture['hash']));
    }
}
