<?php

declare(strict_types=1);

namespace App\Support\Crypto;

use RuntimeException;
use SensitiveParameter;

/**
 * HPKE (RFC 9180) in base mode, single shot, for one suite: KEM
 * MLKEM768-X25519 (X-Wing, 0x647a), HKDF-SHA256 and AES-256-GCM. As
 * draft-ietf-hpke-pq has it, the shared secret of X-Wing goes into the key
 * schedule as it is, without the ExtractAndExpand of a DHKEM.
 *
 * What is sealed is enc ‖ ciphertext ‖ tag, the way Go's crypto/hpke Seal
 * returns it.
 */
final class Hpke
{
    private const int KEM = 0x647A;

    private const int KDF = 0x0001;

    private const int AEAD = 0x0002;

    private const int KEY_SIZE = 32;

    private const int NONCE_SIZE = 12;

    private const int TAG_SIZE = 16;

    /**
     * Encrypt to an X-Wing public key (the sender's side, for tests and for symmetry).
     */
    public static function seal(string $publicKey, #[SensitiveParameter] string $plaintext, string $info = '', string $aad = ''): string
    {
        [$sharedSecret, $enc] = XWing::encapsulate($publicKey);
        [$key, $nonce] = self::keySchedule($sharedSecret, $info);

        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad, self::TAG_SIZE);

        if ($ciphertext === false || ! is_string($tag)) {
            throw new RuntimeException('Could not encrypt (openssl).');
        }

        return $enc.$ciphertext.$tag;
    }

    /**
     * Decrypt what was sealed to the public key of this X-Wing private key.
     */
    public static function open(#[SensitiveParameter] string $privateKey, string $sealed, string $info = '', string $aad = ''): string
    {
        if (strlen($sealed) < XWing::CIPHERTEXT_SIZE + self::TAG_SIZE) {
            throw new RuntimeException('Not an HPKE ciphertext.');
        }

        $enc = substr($sealed, 0, XWing::CIPHERTEXT_SIZE);
        $ciphertext = substr($sealed, XWing::CIPHERTEXT_SIZE, -self::TAG_SIZE);
        $tag = substr($sealed, -self::TAG_SIZE);

        [$key, $nonce] = self::keySchedule(XWing::decapsulate($privateKey, $enc), $info);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad);

        if ($plaintext === false) {
            throw new RuntimeException('The ciphertext cannot be opened with this key.');
        }

        return $plaintext;
    }

    /**
     * KeySchedule (RFC 9180 §5.1) for mode_base, with no PSK; the first
     * message uses the base nonce as it is (sequence number 0).
     *
     * @return array{0: string, 1: string} [key, base_nonce]
     */
    private static function keySchedule(#[SensitiveParameter] string $sharedSecret, string $info): array
    {
        $context = "\x00".self::labeledExtract('', 'psk_id_hash', '').self::labeledExtract('', 'info_hash', $info);
        $secret = self::labeledExtract($sharedSecret, 'secret', '');

        return [
            self::labeledExpand($secret, 'key', $context, self::KEY_SIZE),
            self::labeledExpand($secret, 'base_nonce', $context, self::NONCE_SIZE),
        ];
    }

    private static function labeledExtract(#[SensitiveParameter] string $salt, string $label, #[SensitiveParameter] string $ikm): string
    {
        // HKDF-Extract: an empty salt is HashLen zero bytes, which HMAC pads to the same key.
        return hash_hmac('sha256', 'HPKE-v1'.self::suite().$label.$ikm, $salt, true);
    }

    private static function labeledExpand(#[SensitiveParameter] string $prk, string $label, string $info, int $length): string
    {
        $info = pack('n', $length).'HPKE-v1'.self::suite().$label.$info;
        $output = '';
        $block = '';

        for ($counter = 1; strlen($output) < $length; $counter++) {
            $block = hash_hmac('sha256', $block.$info.chr($counter), $prk, true);
            $output .= $block;
        }

        return substr($output, 0, $length);
    }

    /**
     * suite_id = "HPKE" ‖ I2OSP(kem_id, 2) ‖ I2OSP(kdf_id, 2) ‖ I2OSP(aead_id, 2).
     */
    private static function suite(): string
    {
        return 'HPKE'.pack('nnn', self::KEM, self::KDF, self::AEAD);
    }
}
