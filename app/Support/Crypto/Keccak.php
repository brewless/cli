<?php

declare(strict_types=1);

namespace App\Support\Crypto;

/**
 * Keccak-f[1600] and the sponges FIPS 202 builds on it. PHP's hash() knows
 * SHA3-256 and SHA3-512 but not the extendable-output SHAKE128 and SHAKE256
 * that ML-KEM and X-Wing need, so the permutation lives here.
 *
 * A lane is one PHP int: 64 bits on the 64-bit builds the client runs on,
 * read and written little-endian as FIPS 202 has it.
 */
final class Keccak
{
    /** The round constants of ι, as big-endian hex. */
    private const array ROUND_CONSTANTS = [
        '0000000000000001', '0000000000008082', '800000000000808a', '8000000080008000',
        '000000000000808b', '0000000080000001', '8000000080008081', '8000000000008009',
        '000000000000008a', '0000000000000088', '0000000080008009', '000000008000000a',
        '000000008000808b', '800000000000008b', '8000000000008089', '8000000000008003',
        '8000000000008002', '8000000000000080', '000000000000800a', '800000008000000a',
        '8000000080008081', '8000000000008080', '0000000080000001', '8000000080008008',
    ];

    /** The rotation of each lane in ρ, by index x + 5y. */
    private const array ROTATIONS = [
        0, 1, 62, 28, 27,
        36, 44, 6, 55, 20,
        3, 10, 43, 25, 39,
        41, 45, 15, 21, 8,
        18, 2, 61, 56, 14,
    ];

    /** @var list<int>|null */
    private static ?array $roundConstants = null;

    public static function shake128(string $input, int $length): string
    {
        return self::sponge($input, 168, "\x1f", $length);
    }

    public static function shake256(string $input, int $length): string
    {
        return self::sponge($input, 136, "\x1f", $length);
    }

    public static function sha3_256(string $input): string
    {
        return hash('sha3-256', $input, true);
    }

    public static function sha3_512(string $input): string
    {
        return hash('sha3-512', $input, true);
    }

    /**
     * Absorb the input with the domain bits and pad10*1, then squeeze.
     *
     * @param  int  $rate  in bytes
     * @param  string  $suffix  the domain bits with the first padding bit: 0x06 for SHA-3, 0x1f for SHAKE
     */
    public static function sponge(string $input, int $rate, string $suffix, int $length): string
    {
        $padded = $input.$suffix.str_repeat("\0", ($rate - (strlen($input) + 1) % $rate) % $rate);
        $padded[strlen($padded) - 1] = chr(ord($padded[strlen($padded) - 1]) | 0x80);

        $state = array_fill(0, 25, 0);
        $lanes = intdiv($rate, 8);

        foreach (str_split($padded, $rate) as $block) {
            foreach (array_values((array) unpack('P'.$lanes, $block)) as $index => $lane) {
                $state[$index] ^= (int) $lane;
            }

            $state = self::permute($state);
        }

        $output = '';

        while (true) {
            $output .= pack('P*', ...array_slice($state, 0, $lanes));

            if (strlen($output) >= $length) {
                return substr($output, 0, $length);
            }

            $state = self::permute($state);
        }
    }

    /**
     * Keccak-f[1600]: 24 rounds of θ, ρ, π, χ and ι.
     *
     * @param  list<int>  $a
     * @return list<int>
     */
    public static function permute(array $a): array
    {
        $roundConstants = self::$roundConstants ??= array_map(
            static fn (string $hex): int => (int) unpack('J', (string) hex2bin($hex))[1],
            self::ROUND_CONSTANTS,
        );

        $b = array_fill(0, 25, 0);

        foreach ($roundConstants as $roundConstant) {
            // θ
            $c = [];

            for ($x = 0; $x < 5; $x++) {
                $c[$x] = $a[$x] ^ $a[$x + 5] ^ $a[$x + 10] ^ $a[$x + 15] ^ $a[$x + 20];
            }

            for ($x = 0; $x < 5; $x++) {
                $d = $c[($x + 4) % 5] ^ self::rotate($c[($x + 1) % 5], 1);

                for ($y = 0; $y < 25; $y += 5) {
                    $a[$x + $y] ^= $d;
                }
            }

            // ρ and π: lane (x, y) moves to (y, 2x + 3y).
            for ($x = 0; $x < 5; $x++) {
                for ($y = 0; $y < 5; $y++) {
                    $b[$y + 5 * ((2 * $x + 3 * $y) % 5)] = self::rotate($a[$x + 5 * $y], self::ROTATIONS[$x + 5 * $y]);
                }
            }

            // χ
            for ($y = 0; $y < 25; $y += 5) {
                for ($x = 0; $x < 5; $x++) {
                    $a[$x + $y] = $b[$x + $y] ^ (~$b[($x + 1) % 5 + $y] & $b[($x + 2) % 5 + $y]);
                }
            }

            // ι
            $a[0] ^= $roundConstant;
        }

        return $a;
    }

    /**
     * Rotate a 64-bit lane left; PHP's >> keeps the sign, so the bits shifted in are masked off.
     */
    private static function rotate(int $lane, int $bits): int
    {
        return $bits === 0 ? $lane : ($lane << $bits) | (($lane >> (64 - $bits)) & ((1 << $bits) - 1));
    }
}
