<?php

namespace MetaForge\Discord\Jobs\Concerns;

use DateTimeInterface;

/**
 * Retry policy for jobs that wait for a rate limit.
 *
 * A job that is put back because a limit is reached counts as an attempt. With a small `$tries` a burst larger than a few minutes'
 * allowance would therefore fail without ever having run. These jobs are limited by time and by real exceptions instead.
 */
trait RetriesDiscordWork
{
    public int $tries = 0;

    public int $maxExceptions = 3;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }
}
