<?php

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\UnsignedIntegerObject;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use Laravel\Passkeys\Tests\User;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Uid\Uuid;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredential;
use Webauthn\TrustPath\EmptyTrustPath;

it('verifies a passkey and returns it', function (): void {
    Event::fake();

    $user = User::create([
        'name' => 'John Doe',
        'email' => 'john@example.com',
    ]);

    $credentialId = random_bytes(16);
    $userHandle = (string) $user->id;

    $source = createCredentialSource($userHandle, $credentialId, counter: 5);

    $passkey = $user->passkeys()->create([
        'name' => 'My MacBook',
        'credential_id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'credential' => json_decode(WebAuthn::toJson($source), true),
    ]);

    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: $credentialId,
        response: Mockery::mock(AuthenticatorAssertionResponse::class),
    );

    $options = createRequestOptions();

    $updatedSource = createCredentialSource($userHandle, $credentialId, counter: 6);

    $action = Mockery::mock(VerifyPasskey::class)
        ->makePartial()
        ->shouldAllowMockingProtectedMethods()
        ->shouldReceive('validate')
        ->once()
        ->andReturn($updatedSource)
        ->getMock();

    $result = $action($assertion, $options);

    expect($result)->toBeInstanceOf(Passkey::class);
    expect($result->id)->toBe($passkey->id);
    expect($result->last_used_at)->not->toBeNull();

    $result->refresh();
    expect($result->credential['counter'])->toBe(6);

    Event::assertDispatched(PasskeyVerified::class, fn ($event): bool => $event->user->is($user) && $event->passkey->is($passkey));
});

it('throws exception when response is not an assertion response', function (): void {
    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: 'test-raw-id',
        response: Mockery::mock(AuthenticatorAttestationResponse::class),
    );

    app(VerifyPasskey::class)($assertion, createRequestOptions());
})->throws(InvalidPasskeyException::class, 'Unable to verify passkey');

it('throws exception when passkey is not found', function (): void {
    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: random_bytes(16),
        response: Mockery::mock(AuthenticatorAssertionResponse::class),
    );

    app(VerifyPasskey::class)($assertion, createRequestOptions());
})->throws(InvalidPasskeyException::class, 'Passkey not recognized');

it('throws exception when passkey does not belong to expected user', function (): void {
    $owner = User::create([
        'name' => 'Passkey Owner',
        'email' => 'owner@example.com',
    ]);

    $otherUser = User::create([
        'name' => 'Other User',
        'email' => 'other@example.com',
    ]);

    $credentialId = random_bytes(16);
    $userHandle = (string) $owner->id;
    $source = createCredentialSource($userHandle, $credentialId, counter: 1);

    $owner->passkeys()->create([
        'name' => 'My MacBook',
        'credential_id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'credential' => json_decode(WebAuthn::toJson($source), true),
    ]);

    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: $credentialId,
        response: Mockery::mock(AuthenticatorAssertionResponse::class),
    );

    $action = Mockery::mock(VerifyPasskey::class)
        ->makePartial()
        ->shouldAllowMockingProtectedMethods()
        ->shouldReceive('validate')
        ->never()
        ->getMock();

    $action($assertion, createRequestOptions(), $otherUser);
})->throws(InvalidPasskeyException::class, 'Passkey not recognized');

it('verifies an existing passkey after user handle secret rotation', function (): void {
    config()->set('passkeys.allowed_origins', ['https://localhost']);
    config()->set('passkeys.relying_party_id', 'localhost');
    config()->set('passkeys.user_handle_secret', 'initial-user-handle-secret');

    $user = User::create(['name' => 'John Doe', 'email' => 'john@example.com']);
    $credentialId = random_bytes(16);
    $initialUserHandle = $user->getPasskeyUserHandle();

    $passkey = $user->passkeys()->create([
        'name' => 'My MacBook',
        'credential_id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'credential' => json_decode(WebAuthn::toJson(createCredentialSource($initialUserHandle, $credentialId)), true),
    ]);

    config()->set('passkeys.user_handle_secret', 'rotated-user-handle-secret');

    $options = createRequestOptions();
    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: $credentialId,
        response: createSignedAssertionResponse($options->challenge, 'https://localhost', signCount: 6, rpId: 'localhost'),
    );

    $result = app(VerifyPasskey::class)($assertion, $options, $user);

    expect($result->id)->toBe($passkey->id);
    expect(Base64UrlSafe::decodeNoPadding($result->refresh()->credential['userHandle']))->toBe($initialUserHandle);
});

it('verifies a legacy passkey whose stored user handle is raw binary', function (): void {
    config()->set('passkeys.allowed_origins', ['https://localhost']);
    config()->set('passkeys.relying_party_id', 'localhost');

    $user = User::create(['name' => 'John Doe', 'email' => 'john@example.com']);
    $credentialId = random_bytes(16);

    // Credentials registered before the handle became hex encoded stored raw
    // HMAC bytes. Verification compares against the stored value, so they
    // must keep working when the authenticator returns the handle intact.
    $binaryHandle = hash_hmac('sha256', 'users|'.$user->id, 'legacy-secret', binary: true);

    $passkey = $user->passkeys()->create([
        'name' => 'My MacBook',
        'credential_id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'credential' => json_decode(WebAuthn::toJson(createCredentialSource($binaryHandle, $credentialId)), true),
    ]);

    $options = createRequestOptions();
    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: $credentialId,
        response: createSignedAssertionResponse($options->challenge, 'https://localhost', signCount: 1, rpId: 'localhost', userHandle: $binaryHandle),
    );

    expect(app(VerifyPasskey::class)($assertion, $options)->id)->toBe($passkey->id);
});

it('rejects an assertion whose user handle no longer matches the stored credential', function (): void {
    config()->set('passkeys.allowed_origins', ['https://localhost']);
    config()->set('passkeys.relying_party_id', 'localhost');

    $user = User::create(['name' => 'John Doe', 'email' => 'john@example.com']);
    $credentialId = random_bytes(16);
    $binaryHandle = hash_hmac('sha256', 'users|'.$user->id, 'legacy-secret', binary: true);

    $user->passkeys()->create([
        'name' => 'My iPhone',
        'credential_id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'credential' => json_decode(WebAuthn::toJson(createCredentialSource($binaryHandle, $credentialId)), true),
    ]);

    // iOS Safari decodes binary handles as UTF-8 with replacement, so the
    // handle comes back full of U+FFFD bytes and no longer matches.
    $substitute = mb_substitute_character();
    mb_substitute_character(0xFFFD);
    $corruptedHandle = mb_convert_encoding($binaryHandle, 'UTF-8', 'UTF-8');
    mb_substitute_character($substitute);

    $options = createRequestOptions();
    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: $credentialId,
        response: createSignedAssertionResponse($options->challenge, 'https://localhost', signCount: 1, rpId: 'localhost', userHandle: $corruptedHandle),
    );

    app(VerifyPasskey::class)($assertion, $options);
})->throws(InvalidPasskeyException::class, 'This passkey can no longer be used');

it('rejects an assertion signed for a different challenge', function (): void {
    config()->set('passkeys.allowed_origins', ['https://localhost']);
    config()->set('passkeys.relying_party_id', 'localhost');

    $user = User::create(['name' => 'John Doe', 'email' => 'john@example.com']);
    $credentialId = random_bytes(16);

    $user->passkeys()->create([
        'name' => 'My MacBook',
        'credential_id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'credential' => json_decode(WebAuthn::toJson(createCredentialSource($user->getPasskeyUserHandle(), $credentialId)), true),
    ]);

    // Starting a login in a second tab replaces the options in the session,
    // so the first tab's assertion carries a challenge the server no longer expects.
    $options = createRequestOptions();
    $staleOptions = createRequestOptions();

    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: $credentialId,
        response: createSignedAssertionResponse($staleOptions->challenge, 'https://localhost', signCount: 1, rpId: 'localhost'),
    );

    app(VerifyPasskey::class)($assertion, $options);
})->throws(InvalidPasskeyException::class, 'Unable to verify passkey');

it('throws exception when the passkey user is soft-deleted', function (): void {
    Event::fake();

    config()->set('passkeys.allowed_origins', ['https://localhost']);
    config()->set('passkeys.relying_party_id', 'localhost');

    Schema::create('soft_deleting_users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->softDeletes();
        $table->timestamps();
    });

    Passkeys::useUserModel(SoftDeletingUser::class);

    $user = SoftDeletingUser::create([
        'name' => 'Deleted User',
        'email' => 'deleted@example.com',
    ]);

    $credentialId = random_bytes(16);
    $source = createCredentialSource($user->getPasskeyUserHandle(), $credentialId, counter: 1);

    $passkey = (new Passkey)->forceFill([
        'user_id' => $user->id,
        'name' => 'My MacBook',
        'credential_id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'credential' => json_decode(WebAuthn::toJson($source), true),
    ]);
    $passkey->save();

    $user->delete();

    $options = createRequestOptions();
    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: $credentialId,
        response: createSignedAssertionResponse($options->challenge, 'https://localhost', signCount: 2, rpId: 'localhost'),
    );

    try {
        expect(fn () => app(VerifyPasskey::class)($assertion, $options))
            ->toThrow(InvalidPasskeyException::class, 'Passkey not recognized');

        expect($passkey->fresh()->last_used_at)->toBeNull();
        Event::assertNotDispatched(PasskeyVerified::class);
    } finally {
        Passkeys::useUserModel(User::class);
    }
});

it('rejects an assertion with a malformed DER signature', function (): void {
    config()->set('passkeys.allowed_origins', ['https://localhost']);
    config()->set('passkeys.relying_party_id', 'localhost');

    $user = User::create(['name' => 'John Doe', 'email' => 'john@example.com']);
    $credentialId = random_bytes(16);

    $user->passkeys()->create([
        'name' => 'My MacBook',
        'credential_id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'credential' => json_decode(WebAuthn::toJson(createCredentialSource($user->getPasskeyUserHandle(), $credentialId)), true),
    ]);

    $options = createRequestOptions();
    $signed = createSignedAssertionResponse($options->challenge, 'https://localhost', signCount: 1, rpId: 'localhost');

    $malformed = AuthenticatorAssertionResponse::create(
        clientDataJSON: $signed->clientDataJSON,
        authenticatorData: $signed->authenticatorData,
        signature: 'not-a-valid-der-signature',
        userHandle: $signed->userHandle,
    );

    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: $credentialId,
        response: $malformed,
    );

    app(VerifyPasskey::class)($assertion, $options);
})->throws(InvalidPasskeyException::class, 'Unable to verify passkey');

it('converts InvalidArgumentException from cose verification into InvalidPasskeyException', function (): void {
    config()->set('passkeys.allowed_origins', ['https://localhost']);
    config()->set('passkeys.relying_party_id', 'localhost');

    $user = User::create(['name' => 'John Doe', 'email' => 'john@example.com']);
    $credentialId = random_bytes(16);

    $invalidCurveKey = (string) MapObject::create()
        ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
        ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
        ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(999))
        ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_repeat("\x01", 32)))
        ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_repeat("\x02", 32)));

    $source = CredentialRecord::create(
        publicKeyCredentialId: $credentialId,
        type: 'public-key',
        transports: [],
        attestationType: 'none',
        trustPath: EmptyTrustPath::create(),
        aaguid: Uuid::v4(),
        credentialPublicKey: $invalidCurveKey,
        userHandle: $user->getPasskeyUserHandle(),
        counter: 0,
    );

    $user->passkeys()->create([
        'name' => 'My MacBook',
        'credential_id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'credential' => json_decode(WebAuthn::toJson($source), true),
    ]);

    $options = createRequestOptions();
    $assertion = PublicKeyCredential::create(
        type: 'public-key',
        rawId: $credentialId,
        response: createSignedAssertionResponse($options->challenge, 'https://localhost', signCount: 1, rpId: 'localhost'),
    );

    app(VerifyPasskey::class)($assertion, $options);
})->throws(InvalidPasskeyException::class, 'Unable to verify passkey');

class SoftDeletingUser extends Authenticatable implements PasskeyUser
{
    use PasskeyAuthenticatable;
    use SoftDeletes;

    protected $table = 'soft_deleting_users';

    protected $guarded = [];
}
