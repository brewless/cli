<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Crypto\Hpke;
use App\Support\Crypto\XWing;
use RuntimeException;
use SensitiveParameter;

/**
 * The post-quantum handover: HPKE (RFC 9180, base mode) with KEM
 * MLKEM768-X25519 (X-Wing), HKDF-SHA256 and AES-256-GCM, the info
 * "brewless recovery key" and no AAD, as the runner seals it with Go's
 * crypto/hpke. The private key is the 32-byte X-Wing seed.
 */
final readonly class HybridRecoveryKeyPair implements HandoverKeyPair
{
    public const string ALGORITHM = 'HPKE-MLKEM768X25519';

    public const string INFO = 'brewless recovery key';

    private function __construct(#[SensitiveParameter] private string $private, private string $public) {}

    public static function make(): self
    {
        return self::fromPrivateKey(XWing::generatePrivateKey());
    }

    public static function fromPrivateKey(#[SensitiveParameter] string $privateKey): self
    {
        return new self($privateKey, base64_encode(XWing::publicKey($privateKey)));
    }

    public function algorithm(): string
    {
        return self::ALGORITHM;
    }

    /**
     * The X-Wing public key (1184 bytes of ML-KEM-768, 32 of X25519), base64.
     */
    public function publicKey(): string
    {
        return $this->public;
    }

    /**
     * Open enc ‖ ciphertext ‖ tag, base64.
     */
    public function decrypt(string $ciphertext): string
    {
        $bytes = base64_decode($ciphertext, true);

        try {
            if ($bytes === false) {
                throw new RuntimeException('Not base64.');
            }

            return Hpke::open($this->private, $bytes, self::INFO);
        } catch (RuntimeException) {
            throw new RuntimeException('The recovery key that came back cannot be read with the key of this machine.');
        }
    }
}
