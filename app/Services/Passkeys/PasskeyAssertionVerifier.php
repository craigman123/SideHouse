<?php

namespace App\Services\Passkeys;

use Illuminate\Support\Facades\DB;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Models\Passkey;
use Spatie\LaravelPasskeys\Support\Config;
use Spatie\LaravelPasskeys\Support\Serializer;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\PublicKeyCredential;

class PasskeyAssertionVerifier
{
    public function verify(string $credentialJson, string $optionsJson): ?Passkey
    {
        $credential = Serializer::make()->fromJson($credentialJson, PublicKeyCredential::class);
        if (
            ! $credential instanceof PublicKeyCredential
            || ! $credential->response instanceof AuthenticatorAssertionResponse
            || ! $this->hasUserVerificationFlag($credential->response)
        ) {
            return null;
        }

        return DB::transaction(function () use ($credential, $credentialJson, $optionsJson): ?Passkey {
            $passkeyModel = Config::getPassKeyModel();
            $passkey = $passkeyModel::query()
                ->where('credential_id', $passkeyModel::encodeCredentialId($credential->rawId))
                ->lockForUpdate()
                ->first();

            if (! $passkey) {
                return null;
            }

            $action = Config::getAction('find_passkey', FindPasskeyToAuthenticateAction::class);

            return $action->execute($credentialJson, $optionsJson);
        });
    }

    public function hasUserVerificationFlag(AuthenticatorAssertionResponse $response): bool
    {
        return $response->authenticatorData->isUserVerified();
    }
}
