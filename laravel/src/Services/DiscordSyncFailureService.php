<?php

namespace MetaForge\Discord\Services;

use MetaForge\Discord\Jobs\ApplyDiscordInboundRolesJob;
use MetaForge\Discord\Jobs\SyncUserDiscordRolesJob;
use MetaForge\Discord\Models\DiscordSyncFailure;

class DiscordSyncFailureService
{
    /**
     * @param  list<int>|null  $ids
     * @return array{retried: int, skipped: int}
     */
    public function retryUnresolved(int $limit = 50, bool $dryRun = false, ?array $ids = null): array
    {
        $counts = ['retried' => 0, 'skipped' => 0];

        $query = DiscordSyncFailure::query()
            ->whereNull('resolved_at')
            ->orderBy('id');

        if ($ids !== null && $ids !== []) {
            $query->whereIn('id', $ids);
        }

        $failures = $query
            ->limit(max(1, $limit))
            ->get();

        foreach ($failures as $failure) {
            if (! $this->canRetry($failure)) {
                $counts['skipped']++;

                continue;
            }

            if ($dryRun) {
                $counts['retried']++;

                continue;
            }

            // Resolved first: a retry that fails at once would be recorded on this row while it is still open, and be closed with it.
            $failure->markResolved();

            if (! $this->dispatchRetry($failure)) {
                $failure->forceFill(['resolved_at' => null])->save();
                $counts['skipped']++;

                continue;
            }

            $counts['retried']++;
        }

        return $counts;
    }

    private function canRetry(DiscordSyncFailure $failure): bool
    {
        return in_array($failure->operation, [
            DiscordSyncFailure::OPERATION_OUTBOUND_ROLE_SYNC,
            DiscordSyncFailure::OPERATION_INBOUND_ROLE_SYNC,
        ], true);
    }

    private function dispatchRetry(DiscordSyncFailure $failure): bool
    {
        $payload = $failure->payload ?? [];

        if ($failure->operation === DiscordSyncFailure::OPERATION_OUTBOUND_ROLE_SYNC) {
            $userId = $failure->user_id ?? ($payload['user_id'] ?? null);
            $userClass = $payload['user_class'] ?? config('discord.user_model');

            if (! is_int($userId) && ! is_numeric($userId)) {
                return false;
            }

            dispatch(new SyncUserDiscordRolesJob((int) $userId, (string) $userClass));

            return true;
        }

        if ($failure->operation === DiscordSyncFailure::OPERATION_INBOUND_ROLE_SYNC) {
            $discordUserId = $failure->discord_user_id ?? ($payload['discord_user_id'] ?? null);
            $guildId = $failure->guild_id ?? ($payload['guild_id'] ?? null);
            $roles = $payload['discord_role_ids'] ?? null;

            if (! is_string($discordUserId) || ! is_string($guildId) || ! is_array($roles)) {
                return false;
            }

            // The recorded roles are as old as the failure. Applying them could give back a role that was taken away since.
            dispatch(new ApplyDiscordInboundRolesJob(
                $discordUserId,
                $roles,
                $guildId,
                $payload['previous_role_ids'] ?? null,
                refetch: true,
            ));

            return true;
        }

        return false;
    }
}
