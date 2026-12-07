<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The throttle contract has two halves. The route wiring (which limiter a route
 * uses, and how a refused attempt looks to a caller) is proven through HTTP.
 * The counting rules (how many attempts a budget allows, per account and per IP)
 * are proven at the RateLimiter seam with the same key the middleware builds:
 * md5($limiterName.$limit->key) in ThrottleRequests::handleRequestUsingNamedLimiter().
 *
 * Driving every counting case through POST /login cost about 200 ms per request
 * because StartSession runs on each one (runtime profile, 2026-12-07), while the
 * seam answers the same question in microseconds.
 */
class RateLimitingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('login');
        RateLimiter::clear('api');
        RateLimiter::clear('api_strict');
    }

    /**
     * Mirror the key ThrottleRequests derives for a named limiter.
     */
    private function limiterKey(string $limiterName, string $key): string
    {
        return md5($limiterName.$key);
    }

    private function attemptLogin(): TestResponse
    {
        return $this->post('/login', [
            'email' => 'test@example.com',
            'password' => 'wrongpassword',
        ]);
    }

    #[Test]
    public function the_login_route_counts_five_attempts_per_account_and_ip()
    {
        $key = $this->limiterKey('login', 'test@example.com|127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse(
                RateLimiter::tooManyAttempts($key, 5),
                "attempt {$i} must still fit the five-per-minute budget",
            );
            RateLimiter::hit($key, 60);
        }

        $this->assertTrue(RateLimiter::tooManyAttempts($key, 5));

        // The route itself answers 429 once the budget is spent.
        /** @var User $user */
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($user);
        $this->attemptLogin()->assertStatus(429);
    }

    #[Test]
    public function login_rate_limit_includes_retry_after_header()
    {
        $key = $this->limiterKey('login', 'test@example.com|127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit($key, 60);
        }

        // availableIn() decrements with real time (timer - currentTime), so an exact
        // 60 would fail on any run slow enough to tick a second. The header asserted
        // below is what carries the value to the caller.
        $this->assertGreaterThan(0, RateLimiter::availableIn($key));

        $response = $this->attemptLogin();
        $response->assertStatus(429);
        $this->assertNotNull($response->headers->get('Retry-After'));
    }

    #[Test]
    public function api_requests_are_rate_limited()
    {
        /** @var User $user */
        $user = User::factory()->create(['email_verified_at' => now()]);
        $key = $this->limiterKey('api', $user->id);

        // The first request reaches the handler and spends one unit.
        $this->actingAs($user)->getJson('/api/health')->assertOk();
        $this->assertSame(1, RateLimiter::attempts($key));

        for ($i = 1; $i < 60; $i++) {
            RateLimiter::hit($key, 60);
        }

        $this->assertTrue(RateLimiter::tooManyAttempts($key, 60));
        $this->actingAs($user)->getJson('/api/health')->assertStatus(429);
    }

    #[Test]
    public function different_users_have_separate_rate_limits()
    {
        User::factory()->create(['email' => 'user1@example.com']);
        User::factory()->create(['email' => 'user2@example.com']);

        $user1Key = $this->limiterKey('login', 'user1@example.com|127.0.0.1');
        $user2Key = $this->limiterKey('login', 'user2@example.com|127.0.0.1');

        RateLimiter::hit($user1Key, 60);

        $this->assertSame(1, RateLimiter::attempts($user1Key));
        $this->assertSame(0, RateLimiter::attempts($user2Key));

        // Exhaust user1's budget, then prove the separation through the real route:
        // the key must carry the email, not just the IP, or both accounts would share it.
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit($user1Key, 60);
        }

        $this->assertSame(
            429,
            $this->post('/login', ['email' => 'user1@example.com', 'password' => 'wrongpassword'])->status(),
            'user1 must be refused once its own budget is spent',
        );

        $this->assertNotEquals(
            429,
            $this->post('/login', ['email' => 'user2@example.com', 'password' => 'wrongpassword'])->status(),
            'user2 must keep its own budget while user1 is refused',
        );
    }

    #[Test]
    public function rate_limit_resets_after_time_window()
    {
        // F1 closed (retro 2026-09-26). The middleware hashes named-limiter keys, so a clear() on the
        // raw key never matched the live one. Travelling past the decay tests the stated property
        // directly: the limiter must release the account once its window has elapsed.
        $payload = ['email' => 'test@example.com', 'password' => 'wrongpassword'];

        // Exhaust the window: 5 attempts per minute per email + IP.
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotEquals(429, $this->post('/login', $payload)->status());
        }

        // While the window is open, the sixth attempt is refused.
        $this->assertSame(429, $this->post('/login', $payload)->status());

        // Once the minute has elapsed the same account may attempt again.
        $this->travel(2)->minutes();

        $this->assertNotEquals(
            429,
            $this->post('/login', $payload)->status(),
            'the limiter must release the account after its window elapses',
        );
    }

    #[Test]
    public function email_verification_resend_is_strictly_rate_limited()
    {
        /** @var User $user */
        $user = User::factory()->create(['email_verified_at' => null]);
        $this->actingAs($user);

        $key = $this->limiterKey('email_verification', $user->id);

        for ($i = 0; $i < 3; $i++) {
            $response = $this->post('/email/resend');
            $this->assertNotEquals(429, $response->status());
        }

        $this->assertTrue(RateLimiter::tooManyAttempts($key, 3));
        $this->post('/email/resend')->assertStatus(429);
    }

    #[Test]
    public function rate_limit_response_contains_helpful_message()
    {
        $key = $this->limiterKey('login', 'test@example.com|127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit($key, 60);
        }

        $response = $this->postJson('/login', [
            'email' => 'test@example.com',
            'password' => 'wrongpassword',
        ]);

        $response->assertStatus(429);
        $response->assertJsonStructure([
            'success',
            'message',
            'retry_after',
        ]);

        $this->assertFalse($response->json('success'));
        $this->assertStringContainsString('Too many', $response->json('message'));
    }

    #[Test]
    public function guest_requests_to_the_root_route_are_rate_limited_per_ip()
    {
        // A10 (retro 2026-09-26). RateLimitServiceProvider declares "Global rate limit for
        // unauthenticated users: 30 per minute"; the product owner accepted the shared NAT
        // trade-off on 2026-09-26.
        $key = $this->limiterKey('guest', '127.0.0.1');

        for ($i = 0; $i < 30; $i++) {
            RateLimiter::hit($key, 60);
        }

        $this->assertTrue(RateLimiter::tooManyAttempts($key, 30));
        $this->assertSame(429, $this->get('/')->status());

        // An authenticated user is not guest traffic: the limiter answers Limit::none() for a
        // resolved user, so the same IP keeps working on the same route.
        /** @var User $user */
        $user = User::factory()->create(['email_verified_at' => now()]);

        for ($i = 0; $i < 5; $i++) {
            $this->assertNotEquals(
                429,
                $this->actingAs($user)->get('/')->status(),
                "authenticated request {$i} must never consume the guest budget",
            );
        }
    }

    #[Test]
    public function authenticated_user_can_bypass_guest_rate_limit()
    {
        /** @var User $user */
        $user = User::factory()->create(['email_verified_at' => now()]);

        // / is the route that carries throttle:guest (/sakip carries web,auth,verified only).
        // Exhaust the whole budget, then prove a resolved user is neither refused nor counted.
        $key = $this->limiterKey('guest', '127.0.0.1');

        for ($i = 0; $i < 30; $i++) {
            RateLimiter::hit($key, 60);
        }

        $this->assertSame(429, $this->get('/')->status(), 'the guest budget must be exhausted first');

        for ($i = 0; $i < 3; $i++) {
            $this->assertNotEquals(429, $this->actingAs($user)->get('/')->status());
        }

        $this->assertSame(
            30,
            RateLimiter::attempts($key),
            'an authenticated request must not consume the guest budget',
        );
    }

    #[Test]
    public function rate_limiter_works_with_different_ip_addresses()
    {
        $ip1 = '192.168.1.1';
        $ip2 = '192.168.1.2';

        $firstIpKey = $this->limiterKey('login', 'test@example.com|'.$ip1);
        $secondIpKey = $this->limiterKey('login', 'test@example.com|'.$ip2);

        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit($firstIpKey, 60);
        }

        $this->assertTrue(RateLimiter::tooManyAttempts($firstIpKey, 5));
        $this->assertFalse(
            RateLimiter::tooManyAttempts($secondIpKey, 5),
            'a second IP must keep its own five-per-minute budget',
        );

        // The exhausted IP is refused by the route while the other IP still reaches the handler.
        $this->post('/login', [
            'email' => 'test@example.com',
            'password' => 'wrongpassword',
        ], ['REMOTE_ADDR' => $ip1])->assertStatus(429);

        $this->assertNotEquals(429, $this->post('/login', [
            'email' => 'test@example.com',
            'password' => 'wrongpassword',
        ], ['REMOTE_ADDR' => $ip2])->status());
    }

    #[Test]
    public function the_throttle_middleware_is_attached_to_the_protected_routes(): void
    {
        $login = collect(app('router')->getRoutes()->getByName('auth.login')->gatherMiddleware());
        $this->assertTrue($login->contains('throttle:login'), 'POST /login must use the login limiter');

        $home = collect(app('router')->getRoutes()->getByName('home')->gatherMiddleware());
        $this->assertTrue($home->contains('throttle:guest'), 'the root route must use the guest limiter');
    }
}
