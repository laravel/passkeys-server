<?php

declare(strict_types=1);

namespace Laravel\Passkeys\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\CredentialRecord;
use Webauthn\Exception\InvalidUserHandleException;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

class VerifyPasskey
{
    /**
     * Validate the passkey credential and return the passkey.
     *
     * @throws InvalidPasskeyException
     */
    public function __invoke(
        PublicKeyCredential $credential,
        PublicKeyCredentialRequestOptions $options,
        ?PasskeyUser $user = null
    ): Passkey {
        $response = $this->getResponse($credential);

        /** @var Passkey $passkey */
        $passkey = DB::transaction(function () use ($credential, $options, $user, $response) {
            $passkey = $this->getPasskey($credential, lock: true);

            $this->ensurePasskeyBelongsToUser($passkey, $user);

            $passkeyUser = $this->getPasskeyUser($passkey);

            $source = $this->validate($response, $passkey, $options);

            $this->updatePasskey($passkey, $source);

            PasskeyVerified::dispatch($passkeyUser, $passkey);

            return $passkey;
        });

        return $passkey;
    }

    /**
     * Get the authenticator assertion response from the credential.
     *
     * @throws InvalidPasskeyException
     */
    protected function getResponse(PublicKeyCredential $credential): AuthenticatorAssertionResponse
    {
        if (! $credential->response instanceof AuthenticatorAssertionResponse) {
            throw InvalidPasskeyException::make(__('Unable to verify passkey. Please try again.'));
        }

        return $credential->response;
    }

    /**
     * Get the passkey by credential ID.
     *
     * @throws InvalidPasskeyException
     */
    public function getPasskey(PublicKeyCredential $credential, bool $lock = false): Passkey
    {
        $credentialId = Base64UrlSafe::encodeUnpadded($credential->rawId);

        $query = Passkeys::passkeyModel()::where('credential_id', $credentialId);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first()
            ?? throw InvalidPasskeyException::make(__('Passkey not recognized. It may have been removed from your account.'));
    }

    /**
     * Ensure the passkey belongs to the expected user.
     *
     * @throws InvalidPasskeyException
     */
    public function ensurePasskeyBelongsToUser(Passkey $passkey, ?PasskeyUser $user): void
    {
        if (! $user instanceof PasskeyUser) {
            return;
        }

        $identifier = $user->getKey();

        if (! is_scalar($identifier) || (string) $passkey->user_id !== (string) $identifier) {
            throw InvalidPasskeyException::make(__('Passkey not recognized. It may have been removed from your account.'));
        }
    }

    /**
     * Resolve the user that owns the passkey.
     *
     * @throws InvalidPasskeyException
     */
    protected function getPasskeyUser(Passkey $passkey): PasskeyUser
    {
        $user = $passkey->getRelationValue('user');

        if (! $user instanceof PasskeyUser) {
            throw InvalidPasskeyException::make(__('Passkey not recognized. It may have been removed from your account.'));
        }

        return $user;
    }

    /**
     * Validate the credential against the stored passkey.
     *
     * @throws InvalidPasskeyException
     */
    protected function validate(
        AuthenticatorAssertionResponse $response,
        Passkey $passkey,
        PublicKeyCredentialRequestOptions $options
    ): CredentialRecord {
        $source = WebAuthn::fromJson(
            json_encode($passkey->credential, JSON_THROW_ON_ERROR),
            CredentialRecord::class
        );

        $validator = WebAuthn::assertionValidator();
        $host = Passkeys::relyingPartyId();

        try {
            return $validator->check(
                credentialRecord: $source,
                authenticatorAssertionResponse: $response,
                publicKeyCredentialRequestOptions: $options,
                host: $host,
                userHandle: $source->userHandle,
            );
        } catch (InvalidUserHandleException) {
            // Some platforms corrupt binary user handles by treating them as
            // UTF-8 text, so the handle returned by the authenticator never
            // matches the stored one again. Surface a validation error so
            // the user can re-register the passkey instead of hitting a 500.
            throw InvalidPasskeyException::make(
                __('This passkey can no longer be used. Please remove it from your account and register a new one.')
            );
        } catch (WebauthnException|InvalidArgumentException) {
            throw InvalidPasskeyException::make(__('Unable to verify passkey. Please try again.'));
        }
    }

    /**
     * Update the passkey with the latest credential data.
     *
     * The credential must be persisted after each use to store the updated
     * signature counter, which is used to detect cloned authenticators.
     */
    public function updatePasskey(Passkey $passkey, CredentialRecord $source): void
    {
        $passkey->forceFill([
            'credential' => json_decode(WebAuthn::toJson($source), true, flags: JSON_THROW_ON_ERROR),
            'last_used_at' => now(),
        ])->save();
    }
}
