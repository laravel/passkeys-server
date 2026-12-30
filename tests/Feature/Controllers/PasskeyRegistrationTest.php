<?php

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\PasskeysServiceProvider;
use Laravel\Passkeys\Support\WebAuthn;
use Laravel\Passkeys\Tests\User;

afterEach(function (): void {
    if (method_exists(FormRequest::class, 'failOnUnknownFields')) {
        FormRequest::failOnUnknownFields(false);
    }
    Passkeys::usePasskeyModel(Passkey::class);
    (new ReflectionProperty(Passkeys::class, 'registersRoutes'))->setValue(null, true);
});

it('returns registration options for authenticated user', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options')
        ->assertOk()
        ->assertJsonStructure([
            'options' => [
                'challenge',
                'timeout',
                'rp',
                'user',
            ],
        ]);
});

it('omits null values from browser-facing registration options', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options')
        ->assertOk();

    expect($response->json('options.authenticatorSelection.authenticatorAttachment'))->toBeNull();
    expect($response->json('options.authenticatorSelection'))
        ->not->toHaveKey('authenticatorAttachment')
        ->toHaveKey('residentKey', 'required')
        ->toHaveKey('userVerification', 'required');
});

it('stores registration options in session', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options')
        ->assertOk();

    expect(session('passkey.registration_options'))->not->toBeNull();
});

it('requires password confirmation for registration options', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->actingAs($user)
        ->getJson('/user/passkeys/options')
        ->assertStatus(423)
        ->assertJson([
            'message' => 'Password confirmation required.',
        ]);
});

it('requires authentication for registration options', function (): void {
    $this->getJson('/user/passkeys/options')
        ->assertUnauthorized();
});

it('requires authentication to store a passkey', function (): void {
    $this->postJson('/user/passkeys', [
        'name' => 'My Passkey',
        'credential' => [
            'id' => 'test-id',
            'rawId' => 'test-raw-id',
            'type' => 'public-key',
            'response' => ['test' => 'response'],
        ],
    ])
        ->assertUnauthorized();
});

it('returns validation error when passkey is invalid', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->mock(StorePasskey::class, fn ($mock) => $mock
        ->shouldReceive('__invoke')
        ->andThrow(InvalidPasskeyException::make())
    );

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->withSession(['passkey.registration_options' => 'serialized-options'])
        ->postJson('/user/passkeys', [
            'name' => 'My Passkey',
            'credential' => [
                'id' => 'dGVzdC1pZA',
                'rawId' => 'dGVzdC1pZA',
                'type' => 'public-key',
                'response' => ['test' => 'response'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['credential']);
});

it('returns validation error when the attestation does not answer the registration options', function (): void {
    config()->set('passkeys.allowed_origins', ['https://localhost']);
    config()->set('passkeys.relying_party_id', 'localhost');

    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options')
        ->assertOk();

    $this->postJson('/user/passkeys', [
        'name' => 'My Passkey',
        'credential' => createAttestationCredential(),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['credential' => 'Unable to register passkey. Please try again.']);

    expect($user->passkeys()->count())->toBe(0);
});

it('returns validation errors for empty attributes', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->mock(StorePasskey::class, fn ($mock) => $mock
        ->shouldNotReceive('__invoke')
    );

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->withSession(['passkey.registration_options' => 'serialized-options'])
        ->postJson('/user/passkeys', [
            'name' => '',
            'credential' => [
                'id' => '',
                'rawId' => '',
                'type' => '',
                'response' => '',
            ],
        ])
        ->assertInvalid([
            'name',
            'credential.id',
            'credential.rawId',
            'credential.type',
            'credential.response',
        ]);
});

it('returns validation errors for invalid attributes', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->mock(StorePasskey::class, fn ($mock) => $mock
        ->shouldNotReceive('__invoke')
    );

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->withSession(['passkey.registration_options' => 'serialized-options'])
        ->postJson('/user/passkeys', [
            'name' => ['test'],
            'credential' => [
                'id' => ['test'],
                'rawId' => ['test'],
                'type' => 'invalid-type',
                'response' => 'string',
            ],
        ])
        ->assertInvalid([
            'name',
            'credential.id',
            'credential.rawId',
            'credential.type',
            'credential.response',
        ]);
});

it('returns validation error when session has expired', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson('/user/passkeys', [
            'name' => 'My Passkey',
            'credential' => [
                'id' => 'dGVzdC1pZA',
                'rawId' => 'dGVzdC1pZA',
                'type' => 'public-key',
                'response' => ['test' => 'response'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['credential']);
});

it('requires password confirmation to store a passkey', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->actingAs($user)
        ->postJson('/user/passkeys', [
            'name' => 'My Passkey',
            'credential' => [
                'id' => 'dGVzdC1pZA',
                'rawId' => 'dGVzdC1pZA',
                'type' => 'public-key',
                'response' => ['test' => 'response'],
            ],
        ])
        ->assertStatus(423)
        ->assertJson([
            'message' => 'Password confirmation required.',
        ]);
});

it('requires authentication to delete a passkey', function (): void {
    $this->deleteJson('/user/passkeys/1')
        ->assertUnauthorized();
});

it('returns not found when trying to delete a non-existing passkey', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson('/user/passkeys/1')
        ->assertNotFound();
});

it('deletes a passkey for the authenticated user', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $passkey = $user->passkeys()->create([
        'name' => 'Test Passkey',
        'credential_id' => 'dGVzdC1jcmVkZW50aWFsLWlk',
        'credential' => ['publicKey' => 'test'],
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson("/user/passkeys/{$passkey->id}")
        ->assertOk()
        ->assertJson(['status' => 'passkey-deleted']);

    expect(Passkey::find($passkey->id))->toBeNull();
});

it('resolves passkey route bindings with the configured passkey model', function (): void {
    Passkeys::usePasskeyModel(CustomRouteKeyPasskey::class);

    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $passkey = $user->passkeys()->create([
        'name' => 'Test Passkey',
        'credential_id' => 'dGVzdC1jcmVkZW50aWFsLWlk',
        'credential' => ['publicKey' => 'test'],
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson("/user/passkeys/{$passkey->credential_id}")
        ->assertOk()
        ->assertJson(['status' => 'passkey-deleted']);

    expect(CustomRouteKeyPasskey::find($passkey->id))->toBeNull();
});

it('resolves passkey route bindings when package routes are ignored', function (): void {
    Passkeys::ignoreRoutes();
    (new PasskeysServiceProvider($this->app))->boot();

    Passkeys::usePasskeyModel(CustomRouteKeyPasskey::class);

    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $passkey = $user->passkeys()->create([
        'name' => 'Test Passkey',
        'credential_id' => 'dGVzdC1jdXN0b20tY3JlZGVudGlhbC1pZA',
        'credential' => ['publicKey' => 'test'],
    ]);

    $binding = Route::getBindingCallback('passkey');

    expect($binding($passkey->credential_id))->toBeInstanceOf(CustomRouteKeyPasskey::class)
        ->id->toBe($passkey->id);
});

it("does not reveal whether another user's passkey exists when deleting it", function (): void {
    config(['app.debug' => false]);

    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $otherUser = User::create([
        'name' => 'Other User',
        'email' => 'other@example.com',
    ]);

    $passkey = $user->passkeys()->create([
        'name' => 'Test Passkey',
        'credential_id' => 'dGVzdC1jcmVkZW50aWFsLWlkLW90aGVy',
        'credential' => ['publicKey' => 'test'],
    ]);

    $this->actingAs($otherUser)
        ->withSession(['auth.password_confirmed_at' => time()]);

    $foreign = $this->deleteJson("/user/passkeys/{$passkey->id}")->assertNotFound();

    expect(Passkey::find($passkey->id))->not->toBeNull();

    $passkey->delete();

    $missing = $this->deleteJson("/user/passkeys/{$passkey->id}")->assertNotFound();

    expect($foreign->getContent())->toBe($missing->getContent());
});

it('requires password confirmation to delete a passkey', function (): void {
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $passkey = $user->passkeys()->create([
        'name' => 'Test Passkey',
        'credential_id' => 'dGVzdC1jcmVkZW50aWFsLWlk',
        'credential' => ['publicKey' => 'test'],
    ]);

    $this->actingAs($user)
        ->deleteJson("/user/passkeys/{$passkey->id}")
        ->assertStatus(423)
        ->assertJson([
            'message' => 'Password confirmation required.',
        ]);

    expect(Passkey::find($passkey->id))->not->toBeNull();
});

class CustomRouteKeyPasskey extends Passkey
{
    protected $table = 'passkeys';

    public function getRouteKeyName(): string
    {
        return 'credential_id';
    }
}

it('stores a passkey when unknown fields are rejected', function (): void {
    FormRequest::failOnUnknownFields();

    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $passkey = $user->passkeys()->create([
        'name' => 'My Passkey',
        'credential_id' => 'test-credential-id',
        'credential' => [],
    ]);

    $this->mock(StorePasskey::class)
        ->shouldReceive('__invoke')
        ->once()
        ->andReturn($passkey);

    $credential = createAttestationCredential();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->withSession(['passkey.registration_options' => WebAuthn::toJson(createRegistrationOptions($user))])
        ->postJson('/user/passkeys', [
            'name' => 'My Passkey',
            'credential' => [
                ...$credential,
                'authenticatorAttachment' => 'platform',
                'clientExtensionResults' => ['credProps' => ['rk' => true]],
                'response' => [
                    ...$credential['response'],
                    'transports' => ['hybrid', 'internal'],
                    'publicKeyAlgorithm' => -7,
                    'publicKey' => 'MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE',
                    'authenticatorData' => 'SZYN5YgOjGh0NBcPZHZgW4_krrmihjLHmVzzuoMdl2M',
                ],
            ],
        ])
        ->assertSuccessful();
})->skip(! method_exists(FormRequest::class, 'failOnUnknownFields'), 'Requires a Laravel version that can reject unknown fields.');
