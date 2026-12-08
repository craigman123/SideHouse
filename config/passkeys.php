<?php

use App\Actions\Passkeys\ConfigurePasskeyCeremonyStepManagerFactoryAction;
use App\Actions\Passkeys\GenerateCustomerPasskeyAuthenticationOptionsAction;
use App\Models\User;
use App\Support\PasskeyAllowedOrigins;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyAuthenticationOptionsAction;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use App\Models\Passkey;

return [
    'redirect_to_after_login' => '/my-dashboard',
    'actions' => [
        'generate_passkey_register_options' => GeneratePasskeyRegisterOptionsAction::class,
        'store_passkey' => StorePasskeyAction::class,
        'generate_passkey_authentication_options' => GenerateCustomerPasskeyAuthenticationOptionsAction::class,
        'find_passkey' => FindPasskeyToAuthenticateAction::class,
        'configure_ceremony_step_manager_factory' => ConfigurePasskeyCeremonyStepManagerFactoryAction::class,
    ],
    'relying_party' => [
        'name' => config('app.name'),
        'id' => env('PASSKEY_RP_ID', parse_url((string) config('app.url'), PHP_URL_HOST)),
        'icon' => null,
    ],
    'allowed_origins' => PasskeyAllowedOrigins::fromAppUrl(
        (string) env('APP_URL', 'http://localhost'),
        (string) env('APP_ENV', 'production'),
    ),
    'models' => [
        'passkey' => Passkey::class,
        'authenticatable' => env('AUTH_MODEL', User::class),
    ],
];
