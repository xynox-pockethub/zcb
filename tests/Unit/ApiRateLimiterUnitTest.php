<?php

namespace Tests\Unit;

use Tests\TestCase;
use Illuminate\Support\Facades\RateLimiter;

class ApiRateLimiterUnitTest extends TestCase
{
    public function test_rate_limiter_hit_and_reset()
    {
        $key = 'api_rate:test-key-unit';

        // Ensure clean slate
        RateLimiter::clear($key);

        $max = 2; // allow 2 attempts

        $this->assertFalse(RateLimiter::tooManyAttempts($key, $max));

        // Hit once
        RateLimiter::hit($key, 60);
        $this->assertFalse(RateLimiter::tooManyAttempts($key, $max));

        // Hit second time -> depending on RateLimiter internals this may now be counted as exceeding
        RateLimiter::hit($key, 60);
        $this->assertTrue(RateLimiter::tooManyAttempts($key, $max));

        // Hit third time -> still exceeded
        RateLimiter::hit($key, 60);
        $this->assertTrue(RateLimiter::tooManyAttempts($key, $max));

        // Clear and ensure reset
        RateLimiter::clear($key);
        $this->assertFalse(RateLimiter::tooManyAttempts($key, $max));
    }
}
