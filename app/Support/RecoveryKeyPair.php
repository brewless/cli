<?php

declare(strict_types=1);

namespace App\Support;

use OpenSSLAsymmetricKey;
use RuntimeException;
use SensitiveParameter;

/**
 * The key pair of one recovery-key handover (BL-388 §5.6), made on this
 * machine and kept in memory only. Brewless gets the public half; the runner
 * in the customer's account encrypts the new recovery key with it, so only
 * this process can read what comes back.
 *
 * RSA-OAEP, 3072 bits, SHA-256 for the hash and MGF1, as the console makes it
 * with WebCrypto. PHP's openssl functions only do OAEP with SHA-1, so the
 * padding is undone here (RFC 8017 §7.1.2) after a raw RSA decryption.
 */
final class RecoveryKeyPair
{
    public const string ALGORITHM = 'RSA-OAEP-256';

    private const int HASH_LENGTH = 32;

    private function __construct(private readonly OpenSSLAsymmetricKey $private, private readonly string $public, private readonly int $size) {}

    public static function make(): self
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($key === false || $details === false || ! is_string($details['key'] ?? null)) {
            throw new RuntimeException('Could not make a key pair on this machine (openssl).');
        }

        return new self($key, (string) preg_replace('/-----[^-]+-----|\s+/', '', $details['key']), intdiv((int) $details['bits'] + 7, 8));
    }

    /**
     * The public key as SubjectPublicKeyInfo (DER), base64: what the runner encrypts with.
     */
    public function publicKey(): string
    {
        return $this->public;
    }

    /**
     * The recovery key the runner encrypted with the public key.
     */
    public function decrypt(string $ciphertext): string
    {
        $bytes = base64_decode($ciphertext, true);

        if ($bytes === false || strlen($bytes) !== $this->size || ! openssl_private_decrypt($bytes, $encoded, $this->private, OPENSSL_NO_PADDING) || ! is_string($encoded)) {
            throw new RuntimeException('The recovery key that came back cannot be read with the key of this machine.');
        }

        return $this->unpad(str_pad($encoded, $this->size, "\0", STR_PAD_LEFT));
    }

    /**
     * EME-OAEP decoding with SHA-256 and an empty label.
     */
    private function unpad(#[SensitiveParameter] string $encoded): string
    {
        $maskedSeed = substr($encoded, 1, self::HASH_LENGTH);
        $maskedBlock = substr($encoded, 1 + self::HASH_LENGTH);
        $seed = $maskedSeed ^ self::mask($maskedBlock, self::HASH_LENGTH);
        $block = $maskedBlock ^ self::mask($seed, $this->size - self::HASH_LENGTH - 1);

        $separator = strpos($block, "\x01", self::HASH_LENGTH);
        $padding = $separator === false ? 'x' : substr($block, self::HASH_LENGTH, $separator - self::HASH_LENGTH);

        if ($encoded[0] !== "\0" || ! hash_equals(hash('sha256', '', true), substr($block, 0, self::HASH_LENGTH)) || $separator === false || trim($padding, "\0") !== '') {
            throw new RuntimeException('The recovery key that came back cannot be read with the key of this machine.');
        }

        return substr($block, $separator + 1);
    }

    /**
     * MGF1 with SHA-256.
     */
    public static function mask(string $seed, int $length): string
    {
        $mask = '';

        for ($counter = 0; strlen($mask) < $length; $counter++) {
            $mask .= hash('sha256', $seed.pack('N', $counter), true);
        }

        return substr($mask, 0, $length);
    }
}
