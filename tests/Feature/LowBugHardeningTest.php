<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Regression tests for the Low/Info fixes BUG-025, BUG-026 and BUG-029.
 */
class LowBugHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_and_google_id_are_not_mass_assignable(): void
    {
        // BUG-025: a mass-assignment payload must not be able to grant
        // itself an admin role or claim a Google identity.
        $user = User::create([
            'name' => 'Mass Assignment',
            'email' => 'mass-assignment@example.com',
            'password' => Hash::make('TestPassword123!'),
            'role' => 'super_admin',
            'google_id' => 'attacker-controlled-google-id',
        ]);

        $user->refresh();
        $this->assertSame('customer', $user->role);
        $this->assertNull($user->google_id);

        $user->update(['role' => 'admin', 'google_id' => 'still-not-allowed']);
        $user->refresh();
        $this->assertSame('customer', $user->role);
        $this->assertNull($user->google_id);
    }

    public function test_jwt_is_accepted_from_authorization_header_only(): void
    {
        // BUG-026: query-string, body and cookie tokens are rejected;
        // the Authorization: Bearer header still works.
        config(['jwt.secret' => 'test-only-jwt-secret-for-phpunit']);

        $user = User::factory()->create();
        $token = app(JwtService::class)->generateToken($user);

        $this->getJson('/api/auth/me?token='.$token)->assertUnauthorized();
        $this->postJson('/api/auth/logout', ['token' => $token])->assertUnauthorized();
        $this->withCookie('jwt_token', $token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', $user->email);
    }

    public function test_login_page_renders_without_firebase_configuration(): void
    {
        // BUG-029: no hard-coded Firebase defaults; with the env unset
        // the page must still render (Google sign-in simply stays off).
        config([
            'services.firebase.api_key' => null,
            'services.firebase.auth_domain' => null,
            'services.firebase.project_id' => null,
            'services.firebase.storage_bucket' => null,
            'services.firebase.messaging_sender_id' => null,
            'services.firebase.app_id' => null,
            'services.firebase.measurement_id' => null,
        ]);

        $this->get('/login')->assertOk();
        $this->get('/register')->assertOk();
    }
}
