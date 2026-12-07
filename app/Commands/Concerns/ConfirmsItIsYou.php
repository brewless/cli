<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Support\Api;
use App\Support\ApiException;
use RuntimeException;

/**
 * Some requests Brewless lets through only when the person confirmed it is
 * them a moment ago with a code it mails them (BL-398, BL-529): destructive
 * backup actions, and on production running a command or reading the values
 * of the variables. The confirmation counts for ten minutes for this token.
 */
trait ConfirmsItIsYou
{
    /**
     * Do the work; when Brewless first wants the person to confirm it is
     * them, have a code mailed, ask for it and do the work once more. Three
     * wrong codes end the command.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    protected function confirmingItIsYouWith(Api $api, callable $work): mixed
    {
        try {
            return $work();
        } catch (ApiException $exception) {
            if ($exception->status !== 403 || $exception->error !== 'reauthentication_required') {
                throw $exception;
            }
        }

        if (! $this->input->isInteractive()) {
            throw new RuntimeException('Brewless asks you to confirm it is you with a code it mails you. Run the command again without --no-interaction. A pipeline token cannot do this on production.');
        }

        $api->post('/api/reauthentication');
        $this->line('  Brewless mailed you a six-digit code to confirm it is you. It works for 10 minutes.');

        for ($attempt = 1; ; $attempt++) {
            try {
                $api->post('/api/reauthentication/confirm', ['code' => (string) $this->ask('Code from the mail')]);

                break;
            } catch (ApiException $exception) {
                if ($exception->status !== 422 || $attempt >= 3) {
                    throw $exception;
                }

                $this->components->warn($exception->getMessage());
            }
        }

        return $work();
    }
}
