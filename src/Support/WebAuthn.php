<?php

declare(strict_types=1);

namespace Laravel\Passkeys\Support;

use Cose\Algorithm\Manager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\ECDSA\ES384;
use Cose\Algorithm\Signature\MLDSA\MLDSA44;
use Cose\Algorithm\Signature\MLDSA\MLDSA65;
use Cose\Algorithm\Signature\MLDSA\MLDSA87;
use Cose\Algorithm\Signature\RSA\RS256;
use Laravel\Passkeys\Passkeys;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use UnexpectedValueException;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Denormalizer\WebauthnSerializerFactory;

/**
 * This class provides a static interface to the webauthn-lib package, handling
 * serialization, deserialization, and validation of WebAuthn ceremonies.
 */
final class WebAuthn
{
    /**
     * The cached serializer instance.
     */
    private static ?SerializerInterface $serializer = null;

    /**
     * The cached attestation statement support manager.
     */
    private static ?AttestationStatementSupportManager $attestationStatementSupportManager = null;

    /**
     * Serialize data to JSON.
     */
    public static function toJson(mixed $data): string
    {
        return self::serializer()->serialize($data, 'json');
    }

    /**
     * Serialize data to a browser-facing array, omitting null values.
     *
     * @return array<array-key, mixed>
     */
    public static function toBrowserArray(mixed $data): array
    {
        $serializer = self::serializer();
        assert($serializer instanceof NormalizerInterface);

        $normalized = $serializer->normalize($data, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);

        if (! is_array($normalized)) {
            throw new UnexpectedValueException('Serialized WebAuthn data must normalize to an array.');
        }

        return $normalized;
    }

    /**
     * Deserialize JSON to a specific class.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public static function fromJson(string $json, string $class): mixed
    {
        return self::serializer()->deserialize($json, $class, 'json');
    }

    /**
     * Create the attestation response validator for registration ceremonies.
     */
    public static function attestationValidator(): AuthenticatorAttestationResponseValidator
    {
        return AuthenticatorAttestationResponseValidator::create(
            ceremonyStepManager: self::ceremonyStepManagerFactory()->creationCeremony()
        );
    }

    /**
     * Create the assertion response validator for verification ceremonies.
     */
    public static function assertionValidator(): AuthenticatorAssertionResponseValidator
    {
        return AuthenticatorAssertionResponseValidator::create(
            ceremonyStepManager: self::ceremonyStepManagerFactory()->requestCeremony()
        );
    }

    /**
     * Get the signature algorithms accepted for passkeys, in order of preference.
     */
    public static function algorithmManager(): Manager
    {
        $manager = Manager::create();

        // Post-quantum signatures require PHP 8.4 and OpenSSL 3.5.
        if (MLDSA65::isSupported()) {
            $manager->add(MLDSA65::create(), MLDSA87::create(), MLDSA44::create());
        }

        // ES256 (ECDSA) is supported by most authenticators.
        // RS256 (RSA) is a fallback for older Windows Hello implementations.
        return $manager->add(ES384::create(), ES256::create(), RS256::create());
    }

    /**
     * Get or create the ceremony step manager factory.
     */
    private static function ceremonyStepManagerFactory(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;

        $factory->setAllowedOrigins(Passkeys::allowedOrigins());

        $factory->setAlgorithmManager(self::algorithmManager());

        $factory->setAttestationStatementSupportManager(
            self::attestationStatementSupportManager()
        );

        return $factory;
    }

    /**
     * Get or create the attestation statement support manager.
     *
     * Only "none" attestation is registered, so we accept passkeys without
     * verifying hardware attestation certificates from the authenticator.
     */
    private static function attestationStatementSupportManager(): AttestationStatementSupportManager
    {
        if (! self::$attestationStatementSupportManager instanceof AttestationStatementSupportManager) {
            self::$attestationStatementSupportManager = AttestationStatementSupportManager::create();
            self::$attestationStatementSupportManager->add(NoneAttestationStatementSupport::create());
        }

        return self::$attestationStatementSupportManager;
    }

    /**
     * Get or create the serializer instance.
     */
    private static function serializer(): SerializerInterface
    {
        if (! self::$serializer instanceof SerializerInterface) {
            self::$serializer = (new WebauthnSerializerFactory(
                self::attestationStatementSupportManager()
            ))->create();
        }

        return self::$serializer;
    }

    /**
     * Reset the cached instances (useful for testing).
     */
    public static function flush(): void
    {
        self::$serializer = null;
        self::$attestationStatementSupportManager = null;
    }
}
