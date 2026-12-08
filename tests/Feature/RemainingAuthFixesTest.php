<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Models\User;
use App\Services\JwtService;
use App\Services\OtpService;
use App\Support\FirebaseTokenGuard;
use App\Support\OtpSessionProof;
use App\Support\ValidationRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Regression tests for the remaining re-audit AUTH fixes
 * (BUG-032/037/045/051/056/057 + partials 003/013/014/018, BUG-065).
 */
class RemainingAuthFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => 'test-only-jwt-secret-for-phpunit']);
    }

    private function registerPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test User',
            'email' => 'jwt-register@example.com',
            'phone' => '9876501234',
            'password' => 'TestPassword123!',
            'password_confirmation' => 'TestPassword123!',
        ], $overrides);
    }

    public function test_jwt_registration_requires_otp_and_does_not_verify_email(): void
    {
        // BUG-032: no OTP -> rejected, no account.
        $this->postJson('/api/auth/register', $this->registerPayload())->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['email' => 'jwt-register@example.com']);

        // Wrong OTP -> rejected, no account.
        $otp = app(OtpService::class)->send('9876501234', 'registration')['otp'];
        $wrong = $otp === '000000' ? '111111' : '000000';
        $this->postJson('/api/auth/register', $this->registerPayload(['otp' => $wrong]))
            ->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['email' => 'jwt-register@example.com']);

        // Correct OTP -> created, but email is NOT marked verified.
        $this->postJson('/api/auth/register', $this->registerPayload(['otp' => $otp]))
            ->assertCreated();
        $user = User::where('email', 'jwt-register@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);
    }

    public function test_weak_complexity_password_is_rejected(): void
    {
        // BUG-014: 10+ chars but no mixed case/number/symbol.
        $otp = app(OtpService::class)->send('9876501234', 'registration')['otp'];
        $this->postJson('/api/auth/register', $this->registerPayload([
            'otp' => $otp,
            'password' => 'abcdefghij',
            'password_confirmation' => 'abcdefghij',
        ]))->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_phone_formats_normalise_and_cannot_duplicate(): void
    {
        // BUG-051/018: +91 format is stored canonical...
        $user = User::factory()->create(['phone' => '+91 98765 43210']);
        $this->assertSame('9876543210', $user->fresh()->phone);

        // ...and the same number in another format cannot re-register.
        $otp = app(OtpService::class)->send('9876543210', 'registration')['otp'];
        $this->postJson('/api/auth/register', $this->registerPayload([
            'phone' => '+919876543210', 'otp' => $otp,
        ]))->assertUnprocessable()->assertJsonValidationErrors('phone');
    }

    public function test_password_reset_revokes_existing_jwt(): void
    {
        $user = User::factory()->create(['email' => 'reset@example.com']);
        $token = app(JwtService::class)->generateToken($user);
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/auth/me')->assertOk();

        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make('reset-token-plain'),
            'created_at' => now(),
        ]);
        $this->post('/reset-password', [
            'token' => 'reset-token-plain',
            'email' => $user->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertRedirect();

        // BUG-045: the pre-reset JWT is dead; token is single-use.
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/auth/me')->assertUnauthorized();
        $this->post('/reset-password', [
            'token' => 'reset-token-plain',
            'email' => $user->email,
            'password' => 'OtherPassword123!',
            'password_confirmation' => 'OtherPassword123!',
        ])->assertSessionHasErrors('email');
    }

    public function test_jwt_logout_revokes_refresh_token_too(): void
    {
        $user = User::factory()->create(['password' => Hash::make('TestPassword123!')]);
        $login = $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'TestPassword123!',
        ])->assertOk();
        $access = $login->json('data.access_token');
        $refresh = $login->json('data.refresh_token');

        $this->withHeader('Authorization', 'Bearer '.$access)
            ->postJson('/api/auth/logout')->assertOk();

        // BUG-045: even the un-volunteered refresh token is revoked.
        $this->postJson('/api/auth/refresh', ['refresh_token' => $refresh])->assertUnauthorized();
        $this->withHeader('Authorization', 'Bearer '.$access)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_refresh_rotation_keeps_absolute_expiry(): void
    {
        $user = User::factory()->create();
        $jwt = app(JwtService::class);
        $orig = time() - (1209600 - 120); // 2 minutes of session life left
        $pair = $jwt->generateTokenPair($user, $orig);

        $result = $jwt->refreshToken($pair['refresh_token']);
        $this->assertTrue($result['success']);
        $payload = $jwt->decode($result['data']['refresh_token'])['payload'];
        $this->assertSame($orig, $payload->orig_iat);
        $this->assertLessThanOrEqual($orig + 1209600, $payload->exp);

        // Reusing the rotated-out refresh token fails (BUG-043 claim).
        $this->assertFalse($jwt->refreshToken($pair['refresh_token'])['success']);
    }

    public function test_phone_change_requires_otp_proof(): void
    {
        $user = User::factory()->create(['phone' => '9876501111']);

        $this->actingAs($user)->put('/account/profile', [
            'name' => $user->name, 'phone' => '9876502222',
        ])->assertSessionHasErrors('phone');
        $this->assertSame('9876501111', $user->fresh()->phone);

        $this->actingAs($user)
            ->withSession([OtpSessionProof::key('phone_change', '9876502222') => now()->timestamp])
            ->put('/account/profile', ['name' => $user->name, 'phone' => '+91 98765 02222'])
            ->assertSessionHasNoErrors();
        $this->assertSame('9876502222', $user->fresh()->phone);
    }

    public function test_otp_proof_expires_and_rejects_legacy_boolean(): void
    {
        $session = app('session.store');
        $session->put(OtpSessionProof::key('registration', '9876501234'), true);
        $this->assertFalse(OtpSessionProof::consume($session, 'registration', '9876501234'));

        $session->put(OtpSessionProof::key('registration', '9876501234'), now()->subMinutes(11)->timestamp);
        $this->assertFalse(OtpSessionProof::consume($session, 'registration', '9876501234'));

        OtpSessionProof::grant($session, 'registration', '9876501234');
        $this->assertTrue(OtpSessionProof::consume($session, 'registration', '9876501234'));
        $this->assertFalse(OtpSessionProof::consume($session, 'registration', '9876501234')); // single-use
    }

    public function test_password_reset_otp_send_is_uniform(): void
    {
        User::factory()->create(['phone' => '9876503333']);

        $known = $this->postJson('/otp/send', ['phone' => '9876503333', 'purpose' => 'password_reset']);
        $unknown = $this->postJson('/otp/send', ['phone' => '9876504444', 'purpose' => 'password_reset']);

        // BUG-056: same status and message either way.
        $known->assertOk();
        $unknown->assertOk();
        $this->assertSame(
            str_replace('9876503333', 'PHONE', $known->json('message')),
            str_replace('9876504444', 'PHONE', $unknown->json('message'))
        );
    }

    public function test_register_and_firebase_endpoints_are_throttled(): void
    {
        // BUG-013/051: web register 429s; Firebase login 429s.
        $statuses = [];
        for ($i = 0; $i < 16 && ! in_array(429, $statuses, true); $i++) {
            $statuses[] = $this->post('/register', [])->status();
        }
        $this->assertContains(429, $statuses);

        $statuses = [];
        for ($i = 0; $i < 25 && ! in_array(429, $statuses, true); $i++) {
            $statuses[] = $this->postJson('/auth/google/firebase', [
                'email' => 'x@example.com', 'uid' => 'u', 'id_token' => 'fake',
            ])->status();
        }
        $this->assertContains(429, $statuses);
        $this->assertContains(401, $statuses); // fake token still rejected, not 500
    }

    public function test_google_link_clears_unverified_password_and_detects_conflict(): void
    {
        $resolve = new ReflectionMethod(GoogleAuthController::class, 'resolveGoogleUser');
        $resolve->setAccessible(true);
        $controller = new GoogleAuthController;

        // BUG-037: pre-hijacked unverified account loses its password.
        $victim = User::factory()->create([
            'email' => 'victim@example.com',
            'password' => Hash::make('AttackerPass123!'),
            'email_verified_at' => null,
        ]);
        [$user, $conflict] = $resolve->invoke($controller, 'google-uid-1', 'victim@example.com', 'Victim', null);
        $this->assertFalse($conflict);
        $this->assertSame($victim->id, $user->id);
        $this->assertNull($user->fresh()->password);
        $this->assertNotNull($user->fresh()->email_verified_at);

        // Conflict: google_id and email belong to different accounts.
        User::factory()->create(['email' => 'other@example.com']);
        [$user2, $conflict2] = $resolve->invoke($controller, 'google-uid-1', 'other@example.com', 'Other', null);
        $this->assertTrue($conflict2);
        $this->assertNull($user2);
    }

    public function test_firebase_token_guard_freshness_provider_replay(): void
    {
        $claims = fn (array $data) => new class($data) {
            public function __construct(private array $data) {}
            public function get(string $key) { return $this->data[$key] ?? null; }
        };
        $fresh = ['auth_time' => time(), 'exp' => time() + 3600, 'firebase' => ['sign_in_provider' => 'google.com']];

        $this->assertFalse(FirebaseTokenGuard::passes(
            $claims(array_merge($fresh, ['auth_time' => time() - 3600])), 'google.com', 'tok-stale'));
        $this->assertFalse(FirebaseTokenGuard::passes(
            $claims(array_merge($fresh, ['firebase' => ['sign_in_provider' => 'phone']])), 'google.com', 'tok-provider'));
        $this->assertTrue(FirebaseTokenGuard::passes($claims($fresh), 'google.com', 'tok-once'));
        $this->assertFalse(FirebaseTokenGuard::passes($claims($fresh), 'google.com', 'tok-once')); // replay
    }

    public function test_name_and_pin_validation(): void
    {
        $name = ValidationRules::name();
        $this->assertTrue(Validator::make(['name' => "D'Souza Mary-Jane"], $name)->passes());
        $this->assertFalse(Validator::make(['name' => 'Ram123'], $name)->passes());

        $address = ValidationRules::addressFields(true);
        $base = ['city' => 'New Delhi', 'state' => 'Delhi'];
        $this->assertFalse(Validator::make($base + ['postal_code' => '000000'], $address)->passes());
        $this->assertTrue(Validator::make($base + ['postal_code' => '110001'], $address)->passes());
    }
}
