<?php

namespace Tests\Support;

/**
 * Builds the cache key ThrottleRequests derives for a named limiter, so the
 * tests that spend a budget at the RateLimiter seam and the tests that prove
 * the route contract through HTTP cannot drift onto different keys.
 *
 * Mirrors ThrottleRequests::handleRequestUsingNamedLimiter():
 * md5($limiterName.$limit->key).
 */
trait DerivesLimiterKeys
{
    private function limiterKey(string $limiterName, string $key): string
    {
        return md5($limiterName.$key);
    }
}
