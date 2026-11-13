<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_profile_email_can_be_updated_with_capital_letters(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => 'Test.User@Example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertSame('test.user@example.com', $user->refresh()->email);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_user_can_delete_their_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete('/profile', [
                'password' => 'Password123!',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertSoftDeleted($user);
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->delete('/profile', [
                'password' => 'WrongPassword123!',
            ]);

        $response
            ->assertSessionHasErrors('password')
            ->assertRedirect('/profile');

        $this->assertNotNull($user->fresh());
    }

    public function test_theme_preference_can_be_saved_for_each_valid_value(): void
    {
        $user = User::factory()->create();

        foreach (['light', 'dark', 'system'] as $theme) {
            $response = $this
                ->actingAs($user)
                ->patch('/profile/theme', ['theme' => $theme]);

            $response->assertNoContent();

            $this->assertSame($theme, $user->refresh()->settings['theme']);
        }
    }

    public function test_theme_preference_can_be_saved_by_an_unverified_user(): void
    {
        $user = User::factory()->unverified()->create();

        $this
            ->actingAs($user)
            ->patchJson('/profile/theme', ['theme' => 'dark'])
            ->assertNoContent();

        $this->assertSame('dark', $user->refresh()->settings['theme']);
    }

    public function test_theme_preference_update_preserves_other_settings_keys(): void
    {
        $user = User::factory()->create(['settings' => ['other_pref' => 'keep-me']]);

        $this
            ->actingAs($user)
            ->patch('/profile/theme', ['theme' => 'dark'])
            ->assertNoContent();

        $user->refresh();

        $this->assertSame('dark', $user->settings['theme']);
        $this->assertSame('keep-me', $user->settings['other_pref']);
    }

    public function test_theme_preference_rejects_an_invalid_value(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile/theme', ['theme' => 'not-a-real-theme']);

        $response->assertSessionHasErrors('theme');
        $this->assertNull($user->fresh()->settings['theme'] ?? null);
    }

    public function test_theme_preference_requires_authentication(): void
    {
        $response = $this->patch('/profile/theme', ['theme' => 'dark']);

        $response->assertRedirect('/login');
    }

    public function test_theme_is_shared_with_inertia_when_set(): void
    {
        $user = User::factory()->create(['settings' => ['theme' => 'dark']]);

        $response = $this->actingAs($user)->get('/profile');

        $response->assertInertia(fn ($page) => $page
            ->where('auth.theme', 'dark')
        );
    }

    public function test_theme_is_null_in_inertia_props_when_unset(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/profile');

        $response->assertInertia(fn ($page) => $page
            ->where('auth.theme', null)
        );
    }
}
