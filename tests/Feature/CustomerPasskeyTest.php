<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Passkey;
use App\Services\Passkeys\PasskeyAssertionVerifier;
use App\Support\GuardSessionState;
use App\Support\PasskeyAllowedOrigins;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Models\Concerns\HasPasskeys;
use Spatie\LaravelPasskeys\Support\Config;
use Tests\TestCase;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorData;
use Webauthn\CollectedClientData;

class CustomerPasskeyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'auth.multi_guard' => false,
            'services.brevo.key' => 'fake-brevo-key',
            'mail.from.address' => 'test@example.test',
            'mail.from.name' => 'Side House',
            'passkeys.actions.store_passkey' => FakeCustomerPasskeyStoreAction::class,
        ]);
        Http::fake([
            'https://api.brevo.com/*' => Http::response([], 201),
        ]);
    }

    public function test_registration_accepts_only_webauthn_payload_and_names_the_passkey_from_user_agent(): void
    {
        $customer = User::factory()->create(['role' => 'user']);
        $this->actingAs($customer, 'web');

        $options = $this->postJson('/profile/passkeys/options')->assertOk();
        $this->assertNotEmpty($options->json('user.id'));
        $this->assertNotEmpty(session('passkey-registration-options'));

        $response = $this->withServerVariables([
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/123.0.0.0 Mobile Safari/537.36',
        ])->postJson('/profile/passkeys', [
            'start_registration_response' => '{}',
        ])->assertCreated();

        $this->assertDatabaseHas('passkeys', [
            'authenticatable_id' => $customer->user_id,
            'name' => 'Chrome on Android',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'user.passkey_added',
            'user_id' => $customer->user_id,
        ]);
        $this->assertSame('Chrome on Android', $response->json('passkey.name'));
        $this->assertArrayNotHasKey('data', $response->json('passkey'));
        Http::assertSent(function (ClientRequest $request) use ($customer): bool {
            $payload = json_decode($request->body(), true);

            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && ($payload['to'][0]['email'] ?? null) === $customer->email
                && ($payload['subject'] ?? null) === 'A passkey was added to your account'
                && str_contains((string) ($payload['htmlContent'] ?? ''), 'A passkey was added to your account.');
        });
    }

    public function test_unrecognized_user_agent_uses_sequential_passkey_name(): void
    {
        $customer = User::factory()->create(['role' => 'user']);
        $this->actingAs($customer, 'web');
        $this->postJson('/profile/passkeys/options')->assertOk();

        $this->withServerVariables(['HTTP_USER_AGENT' => 'UnknownBrowser/1.0'])
            ->postJson('/profile/passkeys', ['start_registration_response' => '{}'])
            ->assertCreated()
            ->assertJsonPath('passkey.name', 'Passkey 1');
    }

    public function test_registration_failure_logs_diagnostics_without_credential_data(): void
    {
        config(['passkeys.actions.store_passkey' => FailingCustomerPasskeyStoreAction::class]);
        $customer = User::factory()->create(['role' => 'user']);
        $this->actingAs($customer, 'web');
        $this->postJson('/profile/passkeys/options')->assertOk();

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'Passkey registration failed.'
                    && $context['exception_type'] === RuntimeException::class
                    && $context['exception_message'] === 'Simulated attestation failure.'
                    && $context['options_found_in_session'] === true
                    && is_int($context['options_age_seconds'])
                    && $context['user_verification'] === null
                    && $context['expected_rp_id'] === config('passkeys.relying_party.id')
                    && $context['expected_origins'] === config('passkeys.allowed_origins', [])
                    && $context['received_origin'] === 'https://sidehouse.onrender.com'
                    && array_keys($context) === [
                        'exception_type',
                        'exception_message',
                        'options_found_in_session',
                        'options_age_seconds',
                        'user_verification',
                        'expected_rp_id',
                        'expected_origins',
                        'received_origin',
                    ];
            });

        $this->postJson('/profile/passkeys', [
            'start_registration_response' => '{}',
        ], ['Origin' => 'https://sidehouse.onrender.com'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Unable to add this passkey. Please try again.');
    }

    public function test_production_passkey_origins_use_app_url_and_exclude_localhost(): void
    {
        $origins = PasskeyAllowedOrigins::fromAppUrl(
            'https://sidehouse.onrender.com/',
            'production',
        );

        $this->assertSame(['https://sidehouse.onrender.com'], $origins);
        $this->assertContains('https://sidehouse.onrender.com', $origins);
        $this->assertNotContains('http://localhost', $origins);
        $this->assertNotContains('http://localhost:8000', $origins);
    }

    public function test_customer_can_list_and_remove_only_their_own_passkeys(): void
    {
        $customer = User::factory()->create(['role' => 'user']);
        $otherCustomer = User::factory()->create(['role' => 'user']);
        $owned = $this->storedPasskey($customer, 'Laptop');
        $other = $this->storedPasskey($otherCustomer, 'Phone');
        $this->actingAs($customer, 'web');

        $this->getJson('/profile/passkeys')
            ->assertOk()
            ->assertJsonPath('passkeys.0.name', 'Laptop')
            ->assertJsonMissingPath('passkeys.0.data')
            ->assertJsonMissingPath('passkeys.0.credential_id');

        $this->deleteJson('/profile/passkeys/'.$other->getKey())->assertNotFound();
        $this->deleteJson('/profile/passkeys/'.$owned->getKey())
            ->assertOk()
            ->assertJsonPath('message', 'Passkey removed.');

        $this->assertDatabaseMissing('passkeys', ['id' => $owned->getKey()]);
        $this->assertDatabaseHas('passkeys', ['id' => $other->getKey()]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'user.passkey_removed',
            'user_id' => $customer->user_id,
        ]);
    }

    public function test_customer_profile_and_dashboard_offer_passkey_setup_when_needed(): void
    {
        $customer = User::factory()->create(['role' => 'user']);
        $this->actingAs($customer, 'web');

        $this->get('/profile')
            ->assertOk()
            ->assertSee('data-passkey-manager', false)
            ->assertSee('data-passkey-register', false)
            ->assertDontSee('passkeyCurrentPassword')
            ->assertDontSee('passkeyName');

        $this->get('/my-dashboard')
            ->assertOk()
            ->assertSee('Make your next sign-in easier')
            ->assertSee('data-passkey-register', false);

        $this->storedPasskey($customer, 'Phone');

        $this->get('/my-dashboard')
            ->assertOk()
            ->assertDontSee('Make your next sign-in easier');
    }

    public function test_a_customer_passkey_login_requires_uv_and_skips_customer_totp_after_success(): void
    {
        config(['auth.multi_guard' => true]);
        Auth::shouldUse('web');

        $customer = User::factory()->create([
            'role' => 'user',
            'mfa_enabled' => true,
            'mfa_secret' => 'test-secret',
            'mfa_method' => 'totp',
        ]);
        $passkey = $this->storedPasskey($customer, 'Phone');
        $passkey->load('authenticatable');
        $this->assertSame($customer->user_id, $passkey->authenticatable->user_id);
        $this->assertSame('user', $passkey->authenticatable->role);
        $verifier = new FakePasskeyAssertionVerifier($passkey);
        $this->instance(PasskeyAssertionVerifier::class, $verifier);

        $this->getJson('/auth/passkeys/options')
            ->assertOk()
            ->assertJsonPath('userVerification', 'required');
        $this->assertNotEmpty(session('passkey-authentication-options'));
        $this->assertNotEmpty(session('passkey-authentication-options-created-at'));
        $this->assertFalse(Cache::has(
            'passkeys:used:'.hash('sha256', session('passkey-authentication-options')),
        ));

        $this->postJson('/auth/passkeys/authenticate', [
            'start_authentication_response' => '{}',
        ])->assertOk()
            ->assertJsonPath('message', 'Logged in successfully!');
        $this->assertSame(1, $verifier->calls);

        $this->assertAuthenticatedAs($customer, 'customer');
        $this->assertSame($customer->user_id, (int) session(GuardSessionState::key('mfa_passed_user_id', 'customer')));
        $this->assertNotNull(session(GuardSessionState::key('mfa_passed_at', 'customer')));
        $this->assertNotNull($customer->fresh()->last_login_at);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'user.passkey_logged_in',
            'user_id' => $customer->user_id,
        ]);
    }

    public function test_non_customer_or_locked_passkey_accounts_get_the_same_generic_error(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $lockedCustomer = User::factory()->create(['role' => 'user', 'locked_at' => now()]);

        foreach ([$admin, $lockedCustomer] as $user) {
            $passkey = $this->storedPasskey($user, 'Device');
            $this->instance(PasskeyAssertionVerifier::class, new FakePasskeyAssertionVerifier($passkey));
            $this->getJson('/auth/passkeys/options')->assertOk();
            $this->postJson('/auth/passkeys/authenticate', [
                'start_authentication_response' => '{}',
            ])->assertUnprocessable()
                ->assertJsonPath(
                    'message',
                    'Unable to sign in with that passkey. Try your password instead.',
                );
            Auth::guard('web')->logout();
            Auth::guard('customer')->logout();
        }
    }

    public function test_login_fails_when_the_assertion_verifier_does_not_confirm_uv(): void
    {
        $customer = User::factory()->create(['role' => 'user']);
        $this->instance(PasskeyAssertionVerifier::class, new FakePasskeyAssertionVerifier(null));
        $this->getJson('/auth/passkeys/options')->assertOk();

        $this->postJson('/auth/passkeys/authenticate', [
            'start_authentication_response' => '{}',
        ])->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Unable to sign in with that passkey. Try your password instead.',
            );

        $this->assertGuest('web');
        $this->assertDatabaseMissing('activity_logs', [
            'action' => 'user.passkey_logged_in',
            'user_id' => $customer->user_id,
        ]);
    }

    public function test_the_uv_flag_helper_reads_the_current_authenticator_assertion(): void
    {
        $verifier = new PasskeyAssertionVerifier;
        $clientData = CollectedClientData::create('{}', [
            'type' => 'webauthn.get',
            'challenge' => 'Y2hhbGxlbmdl',
            'origin' => 'https://sidehouse.onrender.com',
        ]);
        $verifiedResponse = AuthenticatorAssertionResponse::create(
            $clientData,
            AuthenticatorData::create('', '', chr(AuthenticatorData::FLAG_UP | AuthenticatorData::FLAG_UV), 0, null, null),
            'signature',
        );
        $unverifiedResponse = AuthenticatorAssertionResponse::create(
            $clientData,
            AuthenticatorData::create('', '', chr(AuthenticatorData::FLAG_UP), 0, null, null),
            'signature',
        );

        $this->assertTrue($verifier->hasUserVerificationFlag($verifiedResponse));
        $this->assertFalse($verifier->hasUserVerificationFlag($unverifiedResponse));
    }

    public function test_login_options_are_throttled(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->getJson('/auth/passkeys/options')->assertOk();
        }

        $this->getJson('/auth/passkeys/options')->assertTooManyRequests();
    }

    public function test_registration_is_limited_to_five_passkeys_per_customer(): void
    {
        $customer = User::factory()->create(['role' => 'user']);
        for ($index = 1; $index <= 5; $index++) {
            $this->storedPasskey($customer, 'Device '.$index);
        }
        $this->actingAs($customer, 'web');

        $this->postJson('/profile/passkeys/options')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You can save up to five passkeys.');
    }

    private function storedPasskey(User $user, string $name): Passkey
    {
        $id = DB::table('passkeys')->insertGetId([
            'authenticatable_id' => $user->user_id,
            'name' => $name,
            'credential_id' => Str::uuid()->toString(),
            'data' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Passkey::query()->findOrFail($id);
    }
}

class FakePasskeyAssertionVerifier extends PasskeyAssertionVerifier
{
    public int $calls = 0;

    public function __construct(private readonly ?Passkey $passkey) {}

    public function verify(string $credentialJson, string $optionsJson): ?Passkey
    {
        $this->calls++;

        return $this->passkey;
    }
}

class FakeCustomerPasskeyStoreAction extends StorePasskeyAction
{
    public function execute(
        HasPasskeys $authenticatable,
        string $passkeyJson,
        string $passkeyOptionsJson,
        string $hostName,
        array $additionalProperties = [],
    ): Passkey {
        $id = DB::table('passkeys')->insertGetId([
            'authenticatable_id' => $authenticatable->getAuthIdentifier(),
            'name' => $additionalProperties['name'],
            'credential_id' => Str::uuid()->toString(),
            'data' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Passkey::query()->findOrFail($id);
    }
}

class FailingCustomerPasskeyStoreAction extends StorePasskeyAction
{
    public function execute(
        HasPasskeys $authenticatable,
        string $passkeyJson,
        string $passkeyOptionsJson,
        string $hostName,
        array $additionalProperties = [],
    ): Passkey {
        throw new RuntimeException('Simulated attestation failure.');
    }
}
