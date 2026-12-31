<?php

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use Cose\Algorithm\Signature\MLDSA\MLDSA65;
use Cose\Algorithms;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use Laravel\Passkeys\Tests\User;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\AuthenticatorData;
use Webauthn\PublicKeyCredential;

/**
 * Generate a key pair the way an authenticator does for the given COSE algorithm.
 *
 * @return array{private_key: OpenSSLAsymmetricKey, digest: int, cose_public_key: string}
 */
function authenticatorKeypair(int $algorithm): array
{
    $mlDsa = [
        Algorithms::COSE_ALGORITHM_ML_DSA_44 => ["\x11", 1312],
        Algorithms::COSE_ALGORITHM_ML_DSA_65 => ["\x12", 1952],
        Algorithms::COSE_ALGORITHM_ML_DSA_87 => ["\x13", 2592],
    ];

    if (isset($mlDsa[$algorithm])) {
        [$oid, $length] = $mlDsa[$algorithm];

        // PKCS #8 with a 32-byte seed (RFC 9881), as PHP cannot generate ML-DSA keys itself.
        $der = hex2bin('3034020100300b06096086480165030403').$oid.hex2bin('04228020').random_bytes(32);
        $privateKey = openssl_pkey_get_private(
            "-----BEGIN PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n").'-----END PRIVATE KEY-----'
        );

        $publicKey = openssl_pkey_get_details($privateKey)['key'];
        $publicKey = base64_decode(preg_replace('/-----.*?-----|\s/', '', $publicKey), true);

        return [
            'private_key' => $privateKey,
            'digest' => 0,
            'cose_public_key' => coseKey([1 => 7, 3 => $algorithm, -1 => substr($publicKey, -$length)]),
        ];
    }

    if ($algorithm === Algorithms::COSE_ALGORITHM_RS256) {
        $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $rsa = openssl_pkey_get_details($privateKey)['rsa'];

        return [
            'private_key' => $privateKey,
            'digest' => OPENSSL_ALGO_SHA256,
            'cose_public_key' => coseKey([1 => 3, 3 => $algorithm, -1 => $rsa['n'], -2 => $rsa['e']]),
        ];
    }

    [$curve, $curveId, $size, $digest] = match ($algorithm) {
        Algorithms::COSE_ALGORITHM_ES256 => ['prime256v1', 1, 32, OPENSSL_ALGO_SHA256],
        Algorithms::COSE_ALGORITHM_ES384 => ['secp384r1', 2, 48, OPENSSL_ALGO_SHA384],
    };

    $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
    $ec = openssl_pkey_get_details($privateKey)['ec'];

    return [
        'private_key' => $privateKey,
        'digest' => $digest,
        'cose_public_key' => coseKey([
            1 => 2,
            3 => $algorithm,
            -1 => $curveId,
            -2 => str_pad($ec['x'], $size, "\0", STR_PAD_LEFT),
            -3 => str_pad($ec['y'], $size, "\0", STR_PAD_LEFT),
        ]),
    ];
}

/**
 * @param  array<int, int|string>  $parameters
 */
function coseKey(array $parameters): string
{
    $integer = fn (int $value) => $value < 0
        ? NegativeIntegerObject::create($value)
        : UnsignedIntegerObject::create($value);

    $map = MapObject::create();

    foreach ($parameters as $label => $value) {
        $map->add($integer($label), is_int($value) ? $integer($value) : ByteStringObject::create($value));
    }

    return (string) $map;
}

/**
 * Register a passkey for the user through the package's own actions.
 *
 * @param  array{cose_public_key: string}  $keypair
 */
function registerPasskey(User $user, array $keypair, string $credentialId): Passkey
{
    $options = app(GenerateRegistrationOptions::class)($user);

    $authData = hash('sha256', 'localhost', binary: true)
        .chr(AuthenticatorData::FLAG_UP | AuthenticatorData::FLAG_UV | AuthenticatorData::FLAG_AT)
        .pack('N', 0)
        .str_repeat("\0", 16)
        .pack('n', strlen($credentialId)).$credentialId
        .$keypair['cose_public_key'];

    $attestationObject = (string) MapObject::create()
        ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
        ->add(TextStringObject::create('attStmt'), MapObject::create())
        ->add(TextStringObject::create('authData'), ByteStringObject::create($authData));

    $credential = credentialFromBrowser($credentialId, 'webauthn.create', $options->challenge, [
        'attestationObject' => $attestationObject,
    ]);

    return app(StorePasskey::class)($user, 'My passkey', $credential, $options);
}

/**
 * Log in with a passkey through the package's own actions.
 *
 * @param  array{private_key: OpenSSLAsymmetricKey, digest: int}  $keypair
 */
function verifyPasskey(array $keypair, string $credentialId): Passkey
{
    $options = app(GenerateVerificationOptions::class)();

    $authData = hash('sha256', 'localhost', binary: true)
        .chr(AuthenticatorData::FLAG_UP | AuthenticatorData::FLAG_UV)
        .pack('N', 1);

    $signed = $authData.hash('sha256', clientDataJson('webauthn.get', $options->challenge), binary: true);
    openssl_sign($signed, $signature, $keypair['private_key'], $keypair['digest']);

    $credential = credentialFromBrowser($credentialId, 'webauthn.get', $options->challenge, [
        'authenticatorData' => $authData,
        'signature' => $signature,
    ]);

    return app(VerifyPasskey::class)($credential, $options);
}

function clientDataJson(string $type, string $challenge): string
{
    return json_encode([
        'type' => $type,
        'challenge' => Base64UrlSafe::encodeUnpadded($challenge),
        'origin' => 'https://localhost',
    ]);
}

/**
 * @param  array<string, string>  $response
 */
function credentialFromBrowser(string $credentialId, string $type, string $challenge, array $response): PublicKeyCredential
{
    $response['clientDataJSON'] = clientDataJson($type, $challenge);

    return WebAuthn::fromJson(json_encode([
        'id' => Base64UrlSafe::encodeUnpadded($credentialId),
        'rawId' => Base64UrlSafe::encodeUnpadded($credentialId),
        'type' => 'public-key',
        'response' => array_map(Base64UrlSafe::encodeUnpadded(...), $response),
    ]), PublicKeyCredential::class);
}

dataset('algorithms', [
    'ML-DSA-65' => [Algorithms::COSE_ALGORITHM_ML_DSA_65],
    'ML-DSA-87' => [Algorithms::COSE_ALGORITHM_ML_DSA_87],
    'ML-DSA-44' => [Algorithms::COSE_ALGORITHM_ML_DSA_44],
    'ES384' => [Algorithms::COSE_ALGORITHM_ES384],
    'ES256' => [Algorithms::COSE_ALGORITHM_ES256],
    'RS256' => [Algorithms::COSE_ALGORITHM_RS256],
]);

beforeEach(function (): void {
    config()->set('passkeys.allowed_origins', ['https://localhost']);

    $this->user = User::create(['name' => 'John Doe', 'email' => 'john@example.com']);
});

it('offers the strongest algorithms first', function (): void {
    $offered = array_column(app(GenerateRegistrationOptions::class)($this->user)->pubKeyCredParams, 'alg');

    expect($offered)->toBe([
        ...(MLDSA65::isSupported() ? [
            Algorithms::COSE_ALGORITHM_ML_DSA_65,
            Algorithms::COSE_ALGORITHM_ML_DSA_87,
            Algorithms::COSE_ALGORITHM_ML_DSA_44,
        ] : []),
        Algorithms::COSE_ALGORITHM_ES384,
        Algorithms::COSE_ALGORITHM_ES256,
        Algorithms::COSE_ALGORITHM_RS256,
    ]);
});

it('registers and verifies a passkey', function (int $algorithm): void {
    if (! WebAuthn::algorithmManager()->has($algorithm)) {
        $this->markTestSkipped('Requires PHP 8.4 and OpenSSL 3.5.');
    }

    $credentialId = random_bytes(16);
    $keypair = authenticatorKeypair($algorithm);

    $passkey = registerPasskey($this->user, $keypair, $credentialId);

    expect(verifyPasskey($keypair, $credentialId)->is($passkey))->toBeTrue();
})->with('algorithms');

it('rejects a signature from another key', function (int $algorithm): void {
    if (! WebAuthn::algorithmManager()->has($algorithm)) {
        $this->markTestSkipped('Requires PHP 8.4 and OpenSSL 3.5.');
    }

    $credentialId = random_bytes(16);

    registerPasskey($this->user, authenticatorKeypair($algorithm), $credentialId);

    verifyPasskey(authenticatorKeypair($algorithm), $credentialId);
})->with('algorithms')->throws(InvalidPasskeyException::class);
