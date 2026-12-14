<?php

declare(strict_types=1);

namespace App\Support\Crypto;

use RuntimeException;
use SensitiveParameter;

/**
 * ML-KEM-768 (FIPS 203): the post-quantum half of X-Wing. Key generation
 * from the seeds d and z, encapsulation from the message m, and decapsulation
 * with the implicit rejection of §6.3. A polynomial is a list of 256
 * coefficients in [0, q).
 *
 * Written to be read next to the standard, not to be fast or free of timing
 * differences: it opens one recovery key per run of the command, on the
 * machine of the person who asked for it.
 */
final class MlKem768
{
    public const int ENCAPSULATION_KEY_SIZE = 1184;

    public const int DECAPSULATION_KEY_SIZE = 2400;

    public const int CIPHERTEXT_SIZE = 1088;

    private const int Q = 3329;

    private const int N = 256;

    private const int K = 3;

    private const int ETA1 = 2;

    private const int ETA2 = 2;

    private const int DU = 10;

    private const int DV = 4;

    /** 128⁻¹ mod q, to scale after the inverse NTT. */
    private const int INVERSE_128 = 3303;

    /** @var list<int>|null ζ^BitRev7(i) mod q */
    private static ?array $zetas = null;

    /** @var list<int>|null ζ^(2·BitRev7(i)+1) mod q */
    private static ?array $gammas = null;

    /**
     * ML-KEM.KeyGen_internal (Algorithm 16).
     *
     * @return array{0: string, 1: string} [encapsulation key, decapsulation key]
     */
    public static function keyPair(#[SensitiveParameter] string $d, #[SensitiveParameter] string $z): array
    {
        if (strlen($d) !== 32 || strlen($z) !== 32) {
            throw new RuntimeException('ML-KEM-768 needs two seeds of 32 bytes.');
        }

        [$rho, $sigma] = str_split(Keccak::sha3_512($d.chr(self::K)), 32);
        $matrix = self::matrix($rho);
        $counter = 0;

        $secret = [];
        $error = [];

        for ($i = 0; $i < self::K; $i++) {
            $secret[$i] = self::ntt(self::cbd(self::prf($sigma, $counter++, self::ETA1), self::ETA1));
        }

        for ($i = 0; $i < self::K; $i++) {
            $error[$i] = self::ntt(self::cbd(self::prf($sigma, $counter++, self::ETA1), self::ETA1));
        }

        $encapsulationKey = '';
        $secretBytes = '';

        for ($i = 0; $i < self::K; $i++) {
            $t = $error[$i];

            for ($j = 0; $j < self::K; $j++) {
                $t = self::add($t, self::multiply($matrix[$i][$j], $secret[$j]));
            }

            $encapsulationKey .= self::encode($t, 12);
            $secretBytes .= self::encode($secret[$i], 12);
        }

        $encapsulationKey .= $rho;

        return [$encapsulationKey, $secretBytes.$encapsulationKey.Keccak::sha3_256($encapsulationKey).$z];
    }

    /**
     * ML-KEM.Encaps_internal (Algorithm 17), with the modulus check of §7.2.
     *
     * @return array{0: string, 1: string} [shared secret, ciphertext]
     */
    public static function encapsulate(string $encapsulationKey, #[SensitiveParameter] string $message): array
    {
        if (strlen($encapsulationKey) !== self::ENCAPSULATION_KEY_SIZE || strlen($message) !== 32) {
            throw new RuntimeException('Not an ML-KEM-768 encapsulation key.');
        }

        $polynomials = substr($encapsulationKey, 0, 384 * self::K);

        if (implode('', array_map(static fn (array $p): string => self::encode($p, 12), self::decodeVector($polynomials, 12))) !== $polynomials) {
            throw new RuntimeException('Not an ML-KEM-768 encapsulation key.');
        }

        [$sharedSecret, $randomness] = str_split(Keccak::sha3_512($message.Keccak::sha3_256($encapsulationKey)), 32);

        return [$sharedSecret, self::encrypt($encapsulationKey, $message, $randomness)];
    }

    /**
     * ML-KEM.Decaps_internal (Algorithm 18): a ciphertext that does not
     * re-encrypt to itself gives the implicit-rejection secret J(z‖c).
     */
    public static function decapsulate(#[SensitiveParameter] string $decapsulationKey, string $ciphertext): string
    {
        if (strlen($decapsulationKey) !== self::DECAPSULATION_KEY_SIZE || strlen($ciphertext) !== self::CIPHERTEXT_SIZE) {
            throw new RuntimeException('Not an ML-KEM-768 key or ciphertext.');
        }

        $secretKey = substr($decapsulationKey, 0, 384 * self::K);
        $encapsulationKey = substr($decapsulationKey, 384 * self::K, self::ENCAPSULATION_KEY_SIZE);
        $hash = substr($decapsulationKey, 768 * self::K + 32, 32);
        $z = substr($decapsulationKey, 768 * self::K + 64, 32);

        $message = self::decrypt($secretKey, $ciphertext);
        [$sharedSecret, $randomness] = str_split(Keccak::sha3_512($message.$hash), 32);
        $rejected = Keccak::shake256($z.$ciphertext, 32);

        return hash_equals($ciphertext, self::encrypt($encapsulationKey, $message, $randomness)) ? $sharedSecret : $rejected;
    }

    /**
     * K-PKE.Encrypt (Algorithm 14).
     */
    private static function encrypt(string $encapsulationKey, #[SensitiveParameter] string $message, #[SensitiveParameter] string $randomness): string
    {
        $t = self::decodeVector(substr($encapsulationKey, 0, 384 * self::K), 12);
        $matrix = self::matrix(substr($encapsulationKey, 384 * self::K, 32));
        $counter = 0;

        $y = [];

        for ($i = 0; $i < self::K; $i++) {
            $y[$i] = self::ntt(self::cbd(self::prf($randomness, $counter++, self::ETA1), self::ETA1));
        }

        $ciphertext = '';

        for ($i = 0; $i < self::K; $i++) {
            $u = array_fill(0, self::N, 0);

            for ($j = 0; $j < self::K; $j++) {
                $u = self::add($u, self::multiply($matrix[$j][$i], $y[$j]));
            }

            $u = self::add(self::inverseNtt($u), self::cbd(self::prf($randomness, $counter++, self::ETA2), self::ETA2));
            $ciphertext .= self::encode(self::compress($u, self::DU), self::DU);
        }

        $v = array_fill(0, self::N, 0);

        for ($i = 0; $i < self::K; $i++) {
            $v = self::add($v, self::multiply($t[$i], $y[$i]));
        }

        $mu = self::decompress(self::decode($message, 1), 1);
        $v = self::add(self::add(self::inverseNtt($v), self::cbd(self::prf($randomness, $counter, self::ETA2), self::ETA2)), $mu);

        return $ciphertext.self::encode(self::compress($v, self::DV), self::DV);
    }

    /**
     * K-PKE.Decrypt (Algorithm 15).
     */
    private static function decrypt(#[SensitiveParameter] string $secretKey, string $ciphertext): string
    {
        $secret = self::decodeVector($secretKey, 12);
        $u = self::decodeVector(substr($ciphertext, 0, 32 * self::DU * self::K), self::DU);
        $v = self::decompress(self::decode(substr($ciphertext, 32 * self::DU * self::K), self::DV), self::DV);

        $product = array_fill(0, self::N, 0);

        for ($i = 0; $i < self::K; $i++) {
            $product = self::add($product, self::multiply($secret[$i], self::ntt(self::decompress($u[$i], self::DU))));
        }

        $w = self::subtract($v, self::inverseNtt($product));

        return self::encode(self::compress($w, 1), 1);
    }

    /**
     * Â, sampled in the NTT domain from ρ: entry (i, j) from SHAKE128(ρ‖j‖i).
     *
     * @return list<list<list<int>>>
     */
    private static function matrix(string $rho): array
    {
        $matrix = [];

        for ($i = 0; $i < self::K; $i++) {
            for ($j = 0; $j < self::K; $j++) {
                $matrix[$i][$j] = self::sampleNtt($rho.chr($j).chr($i));
            }
        }

        return $matrix;
    }

    /**
     * SampleNTT (Algorithm 7): rejection sampling of 12-bit values below q.
     *
     * @return list<int>
     */
    private static function sampleNtt(string $seed): array
    {
        for ($length = 168 * 4; ; $length *= 2) {
            $stream = Keccak::shake128($seed, $length);
            $coefficients = [];

            for ($offset = 0; $offset + 3 <= $length && count($coefficients) < self::N; $offset += 3) {
                $c0 = ord($stream[$offset]);
                $c1 = ord($stream[$offset + 1]);
                $c2 = ord($stream[$offset + 2]);

                $d1 = $c0 + 256 * ($c1 & 0x0F);
                $d2 = ($c1 >> 4) + 16 * $c2;

                if ($d1 < self::Q) {
                    $coefficients[] = $d1;
                }

                if ($d2 < self::Q && count($coefficients) < self::N) {
                    $coefficients[] = $d2;
                }
            }

            if (count($coefficients) === self::N) {
                return $coefficients;
            }
        }
    }

    /**
     * PRF_η(s, b) = SHAKE256(s‖b, 64η).
     */
    private static function prf(string $seed, int $counter, int $eta): string
    {
        return Keccak::shake256($seed.chr($counter), 64 * $eta);
    }

    /**
     * SamplePolyCBD_η (Algorithm 8).
     *
     * @return list<int>
     */
    private static function cbd(string $bytes, int $eta): array
    {
        $bits = self::bits($bytes);
        $coefficients = [];

        for ($i = 0; $i < self::N; $i++) {
            $x = 0;
            $y = 0;

            for ($j = 0; $j < $eta; $j++) {
                $x += $bits[2 * $i * $eta + $j];
                $y += $bits[2 * $i * $eta + $eta + $j];
            }

            $coefficients[] = ($x - $y + self::Q) % self::Q;
        }

        return $coefficients;
    }

    /**
     * NTT (Algorithm 9).
     *
     * @param  list<int>  $f
     * @return list<int>
     */
    private static function ntt(array $f): array
    {
        $zetas = self::zetas();
        $i = 1;

        for ($length = 128; $length >= 2; $length >>= 1) {
            for ($start = 0; $start < self::N; $start += 2 * $length) {
                $zeta = $zetas[$i++];

                for ($j = $start; $j < $start + $length; $j++) {
                    $t = ($zeta * $f[$j + $length]) % self::Q;
                    $f[$j + $length] = ($f[$j] - $t + self::Q) % self::Q;
                    $f[$j] = ($f[$j] + $t) % self::Q;
                }
            }
        }

        return $f;
    }

    /**
     * NTT⁻¹ (Algorithm 10).
     *
     * @param  list<int>  $f
     * @return list<int>
     */
    private static function inverseNtt(array $f): array
    {
        $zetas = self::zetas();
        $i = 127;

        for ($length = 2; $length <= 128; $length <<= 1) {
            for ($start = 0; $start < self::N; $start += 2 * $length) {
                $zeta = $zetas[$i--];

                for ($j = $start; $j < $start + $length; $j++) {
                    $t = $f[$j];
                    $f[$j] = ($t + $f[$j + $length]) % self::Q;
                    $f[$j + $length] = ($zeta * ($f[$j + $length] - $t + self::Q)) % self::Q;
                }
            }
        }

        return array_map(static fn (int $coefficient): int => ($coefficient * self::INVERSE_128) % self::Q, $f);
    }

    /**
     * MultiplyNTTs (Algorithm 11): 128 products of degree-one polynomials.
     *
     * @param  list<int>  $f
     * @param  list<int>  $g
     * @return list<int>
     */
    private static function multiply(array $f, array $g): array
    {
        $gammas = self::gammas();
        $h = [];

        for ($i = 0; $i < 128; $i++) {
            [$a0, $a1, $b0, $b1] = [$f[2 * $i], $f[2 * $i + 1], $g[2 * $i], $g[2 * $i + 1]];

            $h[] = ($a0 * $b0 + (($a1 * $b1) % self::Q) * $gammas[$i]) % self::Q;
            $h[] = ($a0 * $b1 + $a1 * $b0) % self::Q;
        }

        return $h;
    }

    /**
     * @param  list<int>  $f
     * @param  list<int>  $g
     * @return list<int>
     */
    private static function add(array $f, array $g): array
    {
        return array_map(static fn (int $a, int $b): int => ($a + $b) % self::Q, $f, $g);
    }

    /**
     * @param  list<int>  $f
     * @param  list<int>  $g
     * @return list<int>
     */
    private static function subtract(array $f, array $g): array
    {
        return array_map(static fn (int $a, int $b): int => ($a - $b + self::Q) % self::Q, $f, $g);
    }

    /**
     * Compress_d: round(2^d / q · x) mod 2^d.
     *
     * @param  list<int>  $f
     * @return list<int>
     */
    private static function compress(array $f, int $bits): array
    {
        return array_map(static fn (int $x): int => intdiv(($x << $bits) + intdiv(self::Q, 2), self::Q) & ((1 << $bits) - 1), $f);
    }

    /**
     * Decompress_d: round(q / 2^d · y).
     *
     * @param  list<int>  $f
     * @return list<int>
     */
    private static function decompress(array $f, int $bits): array
    {
        return array_map(static fn (int $y): int => ($y * self::Q + (1 << ($bits - 1))) >> $bits, $f);
    }

    /**
     * ByteEncode_d (Algorithm 5): d bits a coefficient, least significant first.
     *
     * @param  list<int>  $f
     */
    private static function encode(array $f, int $bits): string
    {
        $bytes = '';
        $buffer = 0;
        $filled = 0;

        foreach ($f as $coefficient) {
            $buffer |= $coefficient << $filled;
            $filled += $bits;

            while ($filled >= 8) {
                $bytes .= chr($buffer & 0xFF);
                $buffer >>= 8;
                $filled -= 8;
            }
        }

        return $bytes;
    }

    /**
     * ByteDecode_d (Algorithm 6); for d = 12 the values are taken mod q.
     *
     * @return list<int>
     */
    private static function decode(string $bytes, int $bits): array
    {
        $f = [];
        $buffer = 0;
        $filled = 0;
        $mask = (1 << $bits) - 1;

        foreach (unpack('C*', $bytes) ?: [] as $byte) {
            $buffer |= $byte << $filled;
            $filled += 8;

            while ($filled >= $bits) {
                $f[] = $bits === 12 ? ($buffer & $mask) % self::Q : $buffer & $mask;
                $buffer >>= $bits;
                $filled -= $bits;
            }
        }

        return $f;
    }

    /**
     * k polynomials of d bits a coefficient, one after the other.
     *
     * @return list<list<int>>
     */
    private static function decodeVector(string $bytes, int $bits): array
    {
        return array_map(static fn (string $chunk): array => self::decode($chunk, $bits), str_split($bytes, 32 * $bits));
    }

    /**
     * BytesToBits: the bits of each byte, least significant first.
     *
     * @return list<int>
     */
    private static function bits(string $bytes): array
    {
        $bits = [];

        foreach (unpack('C*', $bytes) ?: [] as $byte) {
            for ($i = 0; $i < 8; $i++) {
                $bits[] = ($byte >> $i) & 1;
            }
        }

        return $bits;
    }

    /**
     * @return list<int>
     */
    private static function zetas(): array
    {
        return self::$zetas ??= array_map(static fn (int $i): int => self::power(17, self::reverse7($i)), range(0, 127));
    }

    /**
     * @return list<int>
     */
    private static function gammas(): array
    {
        return self::$gammas ??= array_map(static fn (int $i): int => self::power(17, 2 * self::reverse7($i) + 1), range(0, 127));
    }

    private static function reverse7(int $value): int
    {
        $reversed = 0;

        for ($i = 0; $i < 7; $i++) {
            $reversed |= (($value >> $i) & 1) << (6 - $i);
        }

        return $reversed;
    }

    private static function power(int $base, int $exponent): int
    {
        $result = 1;

        for ($i = 0; $i < $exponent; $i++) {
            $result = ($result * $base) % self::Q;
        }

        return $result;
    }
}
