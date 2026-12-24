<?php

namespace MetaForge\Discord\Jobs\Middleware;

use Closure;
use MetaForge\Discord\Services\DiscordApiException;

/**
 * Waits as long as Discord asks when it rate limits us, and gives up at once on an answer that will not change.
 */
class HandleDiscordApiErrors
{
    public function handle(object $job, Closure $next): void
    {
        try {
            $next($job);
        } catch (DiscordApiException $exception) {
            if ($exception->isRateLimited()) {
                $job->release(max(1, $exception->retryAfter ?? 30));

                return;
            }

            if ($exception->isPermanent()) {
                $job->fail($exception);

                return;
            }

            throw $exception;
        }
    }
}
