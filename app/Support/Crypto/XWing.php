<?php

declare(strict_types=1);

namespace App\Support\Crypto;

use RuntimeException;
use SensitiveParameter;
use SodiumException;

/**
 * X-Wing (draft-connolly-cfrg-xwing-kem): ML-KEM-768 and X25519 in one KEM,
 * secure as long as either half is. HPKE knows it as MLKEM768-X25519, KEM
 * 0x647a. The private key is a 32-byte seed; X25519 comes from libsodium.
 */
final class XWing
{
    public const int PRIVATE_KEY_SIZE = 32;

    public const int PUBLIC_KEY_SIZE = MlKem768::ENCAPSULATION_KEY_SIZE + 32;

    public const int CIPHERTEXT_SIZE = MlKem768::CIPHERTEXT_SIZE + 32;

    /** XWingLabel: the six bytes \.//^\ */
    private const string LABEL = '\\.//^\\';

    public static function generatePrivateKey(): string
    {
        return random_bytes(self::PRIVATE_KEY_SIZE);
    }

    /**
     * pk_M ‖ pk_X: 1184 bytes of ML-KEM-768 and 32 of X25519.
     */
    public static function publicKey(#[SensitiveParameter] string $privateKey): string
    {
        [, $publicKeyM, $privateKeyX] = self::expand($privateKey);

        return $publicKeyM.self::base($privateKeyX);
    }

    /**
     * Encapsulate to a public key; eseed (64 bytes) is random unless a test gives it.
     *
     * @return array{0: string, 1: string} [shared secret, ciphertext ct_M ‖ ct_X]
     */
    public static function encapsulate(string $publicKey, #[SensitiveParameter] ?string $seed = null): array
    {
        $seed ??= random_bytes(64);

        if (strlen($publicKey) !== self::PUBLIC_KEY_SIZE || strlen($seed) !== 64) {
            throw new RuntimeException('Not an X-Wing public key.');
        }

        $publicKeyX = substr($publicKey, MlKem768::ENCAPSULATION_KEY_SIZE);
        $ephemeral = substr($seed, 32, 32);
        $ciphertextX = self::base($ephemeral);
        [$sharedSecretM, $ciphertextM] = MlKem768::encapsulate(substr($publicKey, 0, MlKem768::ENCAPSULATION_KEY_SIZE), substr($seed, 0, 32));

        return [self::combine($sharedSecretM, self::multiply($ephemeral, $publicKeyX), $ciphertextX, $publicKeyX), $ciphertextM.$ciphertextX];
    }

    public static function decapsulate(#[SensitiveParameter] string $privateKey, string $ciphertext): string
    {
        if (strlen($ciphertext) !== self::CIPHERTEXT_SIZE) {
            throw new RuntimeException('Not an X-Wing ciphertext.');
        }

        [$decapsulationKeyM, , $privateKeyX] = self::expand($privateKey);
        $ciphertextX = substr($ciphertext, MlKem768::CIPHERTEXT_SIZE);

        return self::combine(
            MlKem768::decapsulate($decapsulationKeyM, substr($ciphertext, 0, MlKem768::CIPHERTEXT_SIZE)),
            self::multiply($privateKeyX, $ciphertextX),
            $ciphertextX,
            self::base($privateKeyX),
        );
    }

    /**
     * expandDecapsulationKey: SHAKE256(sk, 96) gives the ML-KEM seeds d and z and the X25519 scalar.
     *
     * @return array{0: string, 1: string, 2: string} [dk_M, pk_M, sk_X]
     */
    private static function expand(#[SensitiveParameter] string $privateKey): array
    {
        if (strlen($privateKey) !== self::PRIVATE_KEY_SIZE) {
            throw new RuntimeException('Not an X-Wing private key.');
        }

        $expanded = Keccak::shake256($privateKey, 96);
        [$publicKeyM, $decapsulationKeyM] = MlKem768::keyPair(substr($expanded, 0, 32), substr($expanded, 32, 32));

        return [$decapsulationKeyM, $publicKeyM, substr($expanded, 64, 32)];
    }

    /**
     * SHA3-256(ss_M ‖ ss_X ‖ ct_X ‖ pk_X ‖ XWingLabel).
     */
    private static function combine(#[SensitiveParameter] string $sharedSecretM, #[SensitiveParameter] string $sharedSecretX, string $ciphertextX, string $publicKeyX): string
    {
        return Keccak::sha3_256($sharedSecretM.$sharedSecretX.$ciphertextX.$publicKeyX.self::LABEL);
    }

    private static function base(#[SensitiveParameter] string $scalar): string
    {
        self::needsSodium();

        return sodium_crypto_scalarmult_base($scalar);
    }

    private static function multiply(#[SensitiveParameter] string $scalar, string $point): string
    {
        self::needsSodium();

        try {
            return sodium_crypto_scalarmult($scalar, $point);
        } catch (SodiumException) {
            throw new RuntimeException('Not an X25519 public key.');
        }
    }

    private static function needsSodium(): void
    {
        if (! function_exists('sodium_crypto_scalarmult')) {
            throw new RuntimeException('This PHP has no sodium extension, which the recovery key handover needs for X25519. Install or enable ext-sodium.');
        }
    }
}
