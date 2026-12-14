<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The key pair of one recovery-key handover (BL-388 §5.6), made on this
 * machine and kept in memory only. Brewless gets the public half; the runner
 * in the customer's account encrypts the new recovery key to it, so only
 * this process can read what comes back.
 */
interface HandoverKeyPair
{
    /**
     * The algorithm as the api names it: what the runner encrypts with.
     */
    public function algorithm(): string;

    /**
     * The public key, base64: what Brewless passes on to the runner.
     */
    public function publicKey(): string;

    /**
     * The recovery key the runner encrypted to the public key.
     */
    public function decrypt(string $ciphertext): string;
}
