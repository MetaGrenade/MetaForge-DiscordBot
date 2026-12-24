<?php

namespace MetaForge\Discord\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use MetaForge\Discord\Models\DiscordSyncFailure;
use MetaForge\Discord\Models\DiscordSyncRun;

class PruneDiscordRecordsCommand extends Command
{
    private const CHUNK = 1000;

    protected $signature = 'discord:prune {--days= : Override config discord.retention_days}';

    protected $description = 'Delete old Discord sync runs and resolved sync failures, and close runs that were cut off.';

    public function handle(): int
    {
        // A run is minutes of work. One that still says so a day later was killed, and would show as running for ever.
        $closed = DiscordSyncRun::query()
            ->where('status', DiscordSyncRun::STATUS_RUNNING)
            ->where('created_at', '<', now()->subDay())
            ->update(['status' => DiscordSyncRun::STATUS_FAILED, 'error' => 'The run was interrupted.', 'finished_at' => now()]);

        $option = $this->option('days');
        $days = (int) ($option !== null && $option !== '' ? $option : config('discord.retention_days', 30));

        if ($days < 1) {
            $this->info("Closed {$closed} interrupted run(s). Nothing is deleted: the retention is switched off.");

            return self::SUCCESS;
        }

        $before = now()->subDays($days);
        $runs = $this->deleteInChunks(DiscordSyncRun::query()->where('created_at', '<', $before));
        $failures = $this->deleteInChunks(DiscordSyncFailure::query()->where('resolved_at', '<', $before));

        $this->info("Closed {$closed} interrupted run(s); deleted {$runs} run(s) and {$failures} resolved failure(s) older than {$days} day(s).");

        return self::SUCCESS;
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    private function deleteInChunks(Builder $query): int
    {
        $deleted = 0;

        do {
            $ids = (clone $query)->orderBy('id')->limit(self::CHUNK)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : $query->getModel()->newQuery()->whereKey($ids)->delete();
        } while ($ids->count() === self::CHUNK);

        return $deleted;
    }
}
