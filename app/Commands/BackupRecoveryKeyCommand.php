<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use App\Support\Backups;
use App\Support\HandoverKeyPair;
use App\Support\HybridRecoveryKeyPair;
use App\Support\RecoveryKeyPair;
use Illuminate\Support\Sleep;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

final class BackupRecoveryKeyCommand extends Command
{
    use ManagesBackups;

    /** How many characters of the key are asked back. */
    private const int CHECKED = 4;

    protected $signature = 'backup:recovery-key {environment : The environment to make a new recovery key for}';

    protected $description = 'Make a new recovery key: shown once, here, and never known to Brewless';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();

            $this->line('  A new recovery key opens every backup of '.$slug.' without Brewless and without the key in your Secret Manager.');
            $this->line('  It is made by the runner in your Scaleway project, encrypted for this machine only and shown once.');
            $this->line('  Once you have stored it, the previous recovery key stops working.');

            // The handover the runner prefers; a Brewless that names none only knows RSA.
            $preferred = $backups->status($environment)['recovery_key']['algorithm'] ?? RecoveryKeyPair::ALGORITHM;
            $pair = $this->keyPairFor(is_string($preferred) ? $preferred : RecoveryKeyPair::ALGORITHM);
            // A new key opens every backup: Brewless first asks for a code it mails you (BL-398).
            $request = $this->confirmingItIsYou($backups, fn (): array => $backups->askRecoveryKey($environment, $pair->publicKey(), $pair->algorithm()));
            $handover = $this->awaitHandover($backups, $environment, $request);
            $algorithm = $handover['algorithm'] ?? RecoveryKeyPair::ALGORITHM;

            if (! in_array($algorithm, [HybridRecoveryKeyPair::ALGORITHM, RecoveryKeyPair::ALGORITHM], true)) {
                throw new RuntimeException('The recovery key came back encrypted with '.(is_string($algorithm) ? $algorithm : 'an unnamed algorithm').', which this client does not know. Update it: composer global update brewless/cli');
            }

            if ($algorithm !== $pair->algorithm()) {
                throw new RuntimeException('The recovery key came back encrypted with '.$algorithm.', not for the '.$pair->algorithm().' key this machine sent. Nothing changed; run the command again.');
            }

            $key = $pair->decrypt((string) $handover['ciphertext']);

            $this->newLine();
            $this->line('  Recovery key of <options=bold>'.$slug.'</>:');
            $this->newLine();
            $this->line('    <options=bold>'.$key.'</>');
            $this->newLine();
            $this->line('  Store it now in a password manager or a safe. It is not in the Recovery Kit, and nobody can show it again.');
            $this->line('  Lose it and the key in your Secret Manager, and the backups cannot be read by anyone.');

            if (! $this->checked($key)) {
                $this->components->error('That does not match. The key was not confirmed: it is removed again within 24 hours. Run brewless backup:recovery-key '.$slug.' for a new one.');

                return self::FAILURE;
            }

            $backups->confirmRecoveryKey($environment, (string) $request['id']);

            $this->components->info('Recovery key confirmed. The previous one is removed from every destination.');

            return self::SUCCESS;
        });
    }

    /**
     * A key pair for the handover the runner prefers.
     */
    private function keyPairFor(string $algorithm): HandoverKeyPair
    {
        return match ($algorithm) {
            HybridRecoveryKeyPair::ALGORITHM => HybridRecoveryKeyPair::make(),
            RecoveryKeyPair::ALGORITHM => RecoveryKeyPair::make(),
            default => throw new RuntimeException('The runner encrypts the recovery key with '.$algorithm.', which this client does not know. Update it: composer global update brewless/cli'),
        };
    }

    /**
     * Wait until the runner has made the key and handed it over, encrypted.
     *
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function awaitHandover(Backups $backups, string $environment, array $request): array
    {
        $this->line('  Waiting for the runner...');

        while (($request['status'] ?? 'pending') === 'pending') {
            Sleep::for(5)->seconds();

            $request = $backups->recoveryKey($environment, (string) $request['id']) ?: $request;
        }

        if (($request['status'] ?? '') !== 'ready' || ! is_string($request['ciphertext'] ?? null)) {
            throw new RuntimeException(is_string($request['error']['message'] ?? null)
                ? 'The runner made no recovery key: '.$request['error']['message']
                : 'The runner made no recovery key in time. Nothing changed; run the command again.');
        }

        return $request;
    }

    /**
     * Ask a few characters of the key back, at random places, so a key that
     * was not stored is not confirmed. Brewless never sees the answer.
     */
    private function checked(string $key): bool
    {
        $positions = array_rand(range(0, strlen($key) - 1), self::CHECKED);
        sort($positions);

        $asked = implode(', ', array_map(static fn (int $position): string => (string) ($position + 1), $positions));
        $answer = preg_replace('/\s+/', '', (string) $this->ask('To check you stored it: type characters '.$asked.' of the key, one after the other'));
        $expected = implode('', array_map(static fn (int $position): string => $key[$position], $positions));

        return is_string($answer) && hash_equals($expected, $answer);
    }
}
