<?php

declare(strict_types=1);

use App\Support\Crypto\Hpke;
use App\Support\Crypto\Keccak;
use App\Support\Crypto\MlKem768;
use App\Support\Crypto\XWing;
use App\Support\HybridRecoveryKeyPair;

/**
 * A test vector in tests/fixtures.
 *
 * @return array<string, string>
 */
function cryptoVector(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../fixtures/'.$name.'.json'), true);
}

test('SHAKE128 and SHAKE256 give the FIPS 202 digests of the empty string, and the sponge agrees with SHA-3', function (): void {
    expect(bin2hex(Keccak::shake128('', 32)))->toBe('7f9c2ba4e88f827d616045507605853ed73b8093f6efbc88eb1a6eacfa66ef26')
        ->and(bin2hex(Keccak::shake256('', 64)))->toBe('46b9dd2b0ba88d13233b3feb743eeb243fcd52ea62b81b82b50c27646ed5762fd75dc4ddd8c0f200cb05019d67b592f6fc821c49479ab48640292eacb3b7c4be');

    // Inputs around the rate, where the padding takes a block of its own.
    foreach ([0, 1, 135, 136, 137, 400] as $length) {
        $input = str_repeat('a', $length);

        expect(Keccak::sponge($input, 136, "\x06", 32))->toBe(hash('sha3-256', $input, true));
    }
});

test('ML-KEM-768 agrees with Go on keys, ciphertext, shared secret and implicit rejection', function (): void {
    $vector = cryptoVector('mlkem768-go');
    $seed = (string) hex2bin($vector['seed']);

    [$encapsulationKey, $decapsulationKey] = MlKem768::keyPair(substr($seed, 0, 32), substr($seed, 32));
    [$sharedSecret, $ciphertext] = MlKem768::encapsulate($encapsulationKey, (string) hex2bin($vector['message']));

    expect(hash('sha3-256', $encapsulationKey))->toBe($vector['encapsulation_key_sha3_256'])
        ->and(hash('sha3-256', $ciphertext))->toBe($vector['ciphertext_sha3_256'])
        ->and(bin2hex($sharedSecret))->toBe($vector['shared_secret'])
        ->and(bin2hex(MlKem768::decapsulate($decapsulationKey, $ciphertext)))->toBe($vector['shared_secret']);

    $ciphertext[0] = chr(ord($ciphertext[0]) ^ 1);

    expect(bin2hex(MlKem768::decapsulate($decapsulationKey, $ciphertext)))->toBe($vector['rejected_shared_secret']);
});

test('the X-Wing public key of the runner vector is derived from its seed', function (): void {
    $vector = cryptoVector('hpke-mlkem768x25519');

    expect(base64_encode(XWing::publicKey((string) hex2bin($vector['private_key_hex']))))->toBe($vector['public_key'])
        ->and(HybridRecoveryKeyPair::fromPrivateKey((string) hex2bin($vector['private_key_hex']))->publicKey())->toBe($vector['public_key']);
});

test('the ciphertext the Go runner sealed opens to its plaintext', function (): void {
    $vector = cryptoVector('hpke-mlkem768x25519');

    expect(HybridRecoveryKeyPair::fromPrivateKey((string) hex2bin($vector['private_key_hex']))->decrypt($vector['ciphertext']))->toBe($vector['plaintext']);
});

test('a tampered ciphertext does not open', function (int $offset): void {
    $vector = cryptoVector('hpke-mlkem768x25519');
    $bytes = (string) base64_decode($vector['ciphertext'], true);
    $bytes[$offset] = chr(ord($bytes[$offset]) ^ 1);

    HybridRecoveryKeyPair::fromPrivateKey((string) hex2bin($vector['private_key_hex']))->decrypt(base64_encode($bytes));
})->with([
    'in the ML-KEM ciphertext' => 10,
    'in the X25519 share' => 1100,
    'in the sealed key' => 1125,
    'in the tag' => -1,
])->throws(RuntimeException::class, 'cannot be read with the key of this machine');

test('what is sealed to a fresh key pair opens with it, and with no other', function (): void {
    $pair = HybridRecoveryKeyPair::make();
    $sealed = base64_encode(Hpke::seal((string) base64_decode($pair->publicKey(), true), 'the-recovery-key', HybridRecoveryKeyPair::INFO));

    expect($pair->decrypt($sealed))->toBe('the-recovery-key')
        ->and(fn () => HybridRecoveryKeyPair::make()->decrypt($sealed))->toThrow(RuntimeException::class);

    // The info string is part of the key schedule.
    expect(fn () => $pair->decrypt(base64_encode(Hpke::seal((string) base64_decode($pair->publicKey(), true), 'the-recovery-key', 'other'))))->toThrow(RuntimeException::class);
});
