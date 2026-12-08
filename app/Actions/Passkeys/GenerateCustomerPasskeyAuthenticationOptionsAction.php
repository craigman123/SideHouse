<?php

namespace App\Actions\Passkeys;

use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyAuthenticationOptionsAction;
use Spatie\LaravelPasskeys\Support\Config;
use Spatie\LaravelPasskeys\Support\Serializer;
use Webauthn\PublicKeyCredentialRequestOptions;

class GenerateCustomerPasskeyAuthenticationOptionsAction extends GeneratePasskeyAuthenticationOptionsAction
{
    public function execute(): string
    {
        $options = new PublicKeyCredentialRequestOptions(
            challenge: Str::random(),
            rpId: Config::getRelyingPartyId(),
            allowCredentials: [],
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
        );

        $optionsJson = Serializer::make()->toJson($options);
        Session::put([
            'passkey-authentication-options' => $optionsJson,
            'passkey-authentication-options-created-at' => now()->timestamp,
        ]);

        return $optionsJson;
    }
}
