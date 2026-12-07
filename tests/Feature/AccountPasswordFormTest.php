<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-06): the account settings form
 * posted to a PUT route without @method('PUT'), so every password change
 * answered 405 and the user saw a failed form with no explanation.
 */
class AccountPasswordFormTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'password' => Hash::make('KataSandi#Lama1'),
        ]);
    }

    #[Test]
    public function the_settings_page_renders_a_method_spoofed_password_form(): void
    {
        $user = $this->makeUser();

        $html = $this->actingAs($user)
            ->get(route('settings.account'))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/<form[^>]*action="'.preg_quote(route('settings.password.update'), '/').'"[^>]*>(.*?)<\/form>/s',
            $html,
            'the password form must still post to the update route',
        );

        preg_match(
            '/<form[^>]*action="'.preg_quote(route('settings.password.update'), '/').'"[^>]*>(.*?)<\/form>/s',
            $html,
            $matches,
        );

        $this->assertStringContainsString('name="_method"', $matches[1] ?? '');
        $this->assertMatchesRegularExpression('/name="_method"[^>]*value="PUT"/', $matches[1] ?? '');
        $this->assertStringContainsString('name="_token"', $matches[1] ?? '');
    }

    #[Test]
    public function a_correct_current_password_is_replaced(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->put(route('settings.password.update'), [
                'current_password' => 'KataSandi#Lama1',
                'password' => 'KataSandi#Baru2',
                'password_confirmation' => 'KataSandi#Baru2',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('KataSandi#Baru2', $user->fresh()->password));
    }

    #[Test]
    public function a_wrong_current_password_is_rejected(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->put(route('settings.password.update'), [
                'current_password' => 'Salah#Sekali9',
                'password' => 'KataSandi#Baru2',
                'password_confirmation' => 'KataSandi#Baru2',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('KataSandi#Lama1', $user->fresh()->password));
    }

    #[Test]
    public function an_eight_character_password_is_rejected_by_the_application_password_policy(): void
    {
        $user = $this->makeUser();

        // Mixed case, number and symbol present: only the length rule fails.
        $this->actingAs($user)
            ->put(route('settings.password.update'), [
                'current_password' => 'KataSandi#Lama1',
                'password' => 'Sandi#12',
                'password_confirmation' => 'Sandi#12',
            ])
            ->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('KataSandi#Lama1', $user->fresh()->password));
    }

    #[Test]
    public function a_get_request_is_not_accepted_on_the_update_route(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->get(route('settings.password.update'))
            ->assertStatus(405);
    }
}
