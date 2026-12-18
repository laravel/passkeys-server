<?php

use Illuminate\Foundation\Http\FormRequest;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Support\WebAuthn;
use Laravel\Passkeys\Tests\User;

afterEach(function (): void {
    if (method_exists(FormRequest::class, 'failOnUnknownFields')) {
        FormRequest::failOnUnknownFields(false);
    }
});

it('returns login options', function (): void {
    $this->getJson('/passkeys/login/options')
        ->assertOk()
        ->assertJsonStructure([
            'options' => [
                'challenge',
                'timeout',
                'rpId',
            ],
        ]);
});

it('stores login options in session', function (): void {
    $this->getJson('/passkeys/login/options')->assertOk();

    expect(session('passkey.verification_options'))->not->toBeNull();
});

it('returns validation error when passkey is invalid', function (): void {
    $this->mock(VerifyPasskey::class, fn ($mock) => $mock
        ->shouldReceive('__invoke')
        ->andThrow(InvalidPasskeyException::make())
    );

    $this->withSession(['passkey.verification_options' => WebAuthn::toJson(createRequestOptions())])
        ->postJson('/passkeys/login', [
            'credential' => [
                'id' => 'dGVzdC1pZA',
                'rawId' => 'dGVzdC1pZA',
                'type' => 'public-key',
                'response' => ['test' => 'response'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['credential']);

    $this->assertGuest();
});

it('returns validation error when verification throws unexpected exception', function (): void {
    $this->mock(VerifyPasskey::class, fn ($mock) => $mock
        ->shouldReceive('__invoke')
        ->andThrow(new RuntimeException('Unexpected'))
    );

    $this->withSession(['passkey.verification_options' => WebAuthn::toJson(createRequestOptions())])
        ->postJson('/passkeys/login', [
            'credential' => [
                'id' => 'dGVzdC1pZA',
                'rawId' => 'dGVzdC1pZA',
                'type' => 'public-key',
                'response' => ['test' => 'response'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['credential']);

    $this->assertGuest();
});

it('returns validation error when session has expired', function (): void {
    $this->postJson('/passkeys/login', [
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

it('returns validation errors for empty attributes', function (): void {
    $this->withSession(['passkey.verification_options' => WebAuthn::toJson(createRequestOptions())])
        ->postJson('/passkeys/login', [
            'credential' => [
                'id' => '',
                'rawId' => '',
                'type' => '',
                'response' => '',
            ],
        ])
        ->assertInvalid([
            'credential.id',
            'credential.rawId',
            'credential.type',
            'credential.response',
        ]);

    $this->assertGuest();
});

it('returns validation errors for invalid attributes', function (): void {
    $this->withSession(['passkey.verification_options' => WebAuthn::toJson(createRequestOptions())])
        ->postJson('/passkeys/login', [
            'credential' => [
                'id' => ['test'],
                'rawId' => ['test'],
                'type' => 'invalid-type',
                'response' => 'string',
            ],
            'remember' => 'string',
        ])
        ->assertInvalid([
            'credential.id',
            'credential.rawId',
            'credential.type',
            'credential.response',
            'remember',
        ]);

    $this->assertGuest();
});

it('logs in when unknown fields are rejected', function (): void {
    FormRequest::failOnUnknownFields();

    $user = User::create([
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    $passkey = $user->passkeys()->create([
        'name' => 'Test Passkey',
        'credential_id' => 'test-credential-id',
        'credential' => [],
    ]);

    $this->mock(VerifyPasskey::class)
        ->shouldReceive('__invoke')
        ->once()
        ->andReturn($passkey);

    $this->withSession(['passkey.verification_options' => WebAuthn::toJson(createRequestOptions())])
        ->postJson('/passkeys/login', [
            'credential' => [
                ...createAssertionCredential(),
                'authenticatorAttachment' => 'platform',
                'clientExtensionResults' => [],
            ],
            'remember' => true,
        ])
        ->assertOk();

    $this->assertAuthenticatedAs($user);
})->skip(! method_exists(FormRequest::class, 'failOnUnknownFields'), 'Requires a Laravel version that can reject unknown fields.');
