<?php

namespace MetaForge\Discord\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use MetaForge\Discord\Jobs\SyncUserDiscordRolesJob;
use MetaForge\Discord\Models\DiscordRoleMapping;
use MetaForge\Discord\Models\DiscordSyncFailure;
use MetaForge\Discord\Models\DiscordSyncRun;
use MetaForge\Discord\Models\DiscordUserSyncState;
use MetaForge\Discord\Support\DiscordGuildResolver;
use MetaForge\Discord\Support\DiscordObservability;
use MetaForge\Discord\Support\DiscordRoleEcho;
use MetaForge\Discord\Support\DiscordSnowflake;
use MetaForge\Discord\Support\DiscordStructuredLog;

class RoleSyncResult
{
    public function __construct(
        public readonly string $status,
        public readonly ?string $message = null,
    ) {}
}

class RoleSyncService
{
    public function __construct(
        private readonly DiscordApiClient $client,
        private readonly DiscordGuildResolver $guilds,
        private readonly DiscordMemberLookupService $members,
    ) {}

    /**
     * Queue outbound sync jobs for linked Discord users (chunked; respects unique job dedupe).
     *
     * @return array{queued: int, processed: int}
     */
    public function dispatchSyncJobsForLinkedUsers(string $trigger = DiscordSyncRun::TRIGGER_COMMAND): array
    {
        return $this->dispatchInBulk($this->linkedAccounts(), $trigger);
    }

    /**
     * @return array{queued: int, processed: int}
     */
    public function dispatchStaleSyncJobs(?int $hours = null): array
    {
        $hours ??= $this->staleHours();

        return $this->dispatchInBulk(
            $this->staleLinkedAccounts(now()->subHours($hours)),
            DiscordSyncRun::TRIGGER_SCHEDULE,
            ['stale_hours' => $hours],
        );
    }

    /**
     * Sync every linked user in this process.
     *
     * @return array{synced: int, skipped: int, failed: int, processed: int}
     */
    public function syncAllUsers(bool $dryRun = false, string $trigger = DiscordSyncRun::TRIGGER_COMMAND): array
    {
        return $this->syncInBulk($this->linkedAccounts(), $dryRun, $trigger);
    }

    /**
     * @return array{synced: int, skipped: int, failed: int, processed: int}
     */
    public function syncStaleUsers(bool $dryRun = false, ?int $hours = null): array
    {
        $hours ??= $this->staleHours();

        return $this->syncInBulk(
            $this->staleLinkedAccounts(now()->subHours($hours)),
            $dryRun,
            DiscordSyncRun::TRIGGER_SCHEDULE,
            ['stale_hours' => $hours],
        );
    }

    /**
     * @return Collection<int, int>
     */
    public function staleLinkedUserIds(?Carbon $threshold = null): Collection
    {
        return $this->staleLinkedAccounts($threshold ?? now()->subHours($this->staleHours()))->pluck('user_id');
    }

    public function staleLinkedUserCount(): int
    {
        return $this->staleLinkedAccounts(now()->subHours($this->staleHours()))->count();
    }

    public function syncUser(Model $user, bool $dryRun = false): RoleSyncResult
    {
        if (! config('discord.role_sync_enabled')) {
            return $this->finish($user, new RoleSyncResult('skipped', 'Role sync is disabled.'), $dryRun);
        }

        $guildId = (string) ($this->guilds->primaryGuildId() ?? '');
        if ($guildId === '') {
            return $this->finish($user, new RoleSyncResult('skipped', 'DISCORD_GUILD_ID is not configured.'), $dryRun);
        }

        $discordUserId = $this->members->discordIdForUser($user->getKey());
        if ($discordUserId === null) {
            return $this->finish($user, new RoleSyncResult('skipped', 'User has no linked Discord account.'), $dryRun);
        }

        $managedRoles = $this->managedDiscordRoleIds();
        if ($managedRoles === []) {
            return $this->finish($user, new RoleSyncResult('skipped', 'No role mappings with sync_to_discord enabled.'), $dryRun);
        }

        // None is an answer too: whoever has lost their last mapped role has to lose the Discord role with it.
        $desiredRoles = $this->desiredDiscordRoleIds($user);

        if ($dryRun) {
            return new RoleSyncResult('synced', 'Dry run — would apply '.count($desiredRoles).' role(s).');
        }

        try {
            $applied = $this->applyManagedRoles($guildId, $discordUserId, $managedRoles, $desiredRoles);
        } catch (\Throwable $exception) {
            $this->recordSyncState($user, new RoleSyncResult('failed', $exception->getMessage()));
            DiscordStructuredLog::warning('discord.role_sync.outbound.error', [
                'user_id' => $user->getKey(),
                'guild_id' => $guildId,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        // Not a failure: there is nothing to retry until they join, and joining queues a sync.
        if ($applied === null) {
            return $this->finish($user, new RoleSyncResult('skipped', 'User is not a member of the configured guild.'));
        }

        DiscordSyncFailure::resolveOpen(DiscordSyncFailure::OPERATION_OUTBOUND_ROLE_SYNC, (int) $user->getKey());

        if ($applied) {
            DiscordStructuredLog::info('discord.role_sync.outbound.applied', [
                'user_id' => $user->getKey(),
                'guild_id' => $guildId,
                'role_count' => count($desiredRoles),
            ]);
            DiscordObservability::recordCounter('discord.role_sync.outbound.applied', [
                'guild_id' => $guildId,
            ]);
        }

        return $this->finish($user, new RoleSyncResult('synced', $applied ? null : 'Already up to date.'));
    }

    /**
     * Take every role this app manages from a Discord account that no longer belongs to a user (unlinked, or the user was deleted).
     */
    public function revokeManagedRoles(string $discordUserId): RoleSyncResult
    {
        if (! config('discord.role_sync_enabled')) {
            return new RoleSyncResult('skipped', 'Role sync is disabled.');
        }

        $guildId = (string) ($this->guilds->primaryGuildId() ?? '');
        $managedRoles = $this->managedDiscordRoleIds();

        if ($guildId === '' || $managedRoles === [] || ! DiscordSnowflake::isValid($discordUserId)) {
            return new RoleSyncResult('skipped', 'Nothing to revoke.');
        }

        // Linked again since, perhaps to somebody else: that user's own sync decides.
        if ($this->members->findUserByDiscordId($discordUserId) !== null) {
            return new RoleSyncResult('skipped', 'Discord account is linked to a user.');
        }

        $applied = $this->applyManagedRoles($guildId, $discordUserId, $managedRoles, []);

        if ($applied === null) {
            return new RoleSyncResult('skipped', 'User is not a member of the configured guild.');
        }

        if ($applied) {
            DiscordStructuredLog::info('discord.role_sync.outbound.revoked', [
                'discord_user_id' => $discordUserId,
                'guild_id' => $guildId,
            ]);
        }

        return new RoleSyncResult('synced');
    }

    /**
     * @param  list<string>  $managed  every role id this app decides about
     * @param  list<string>  $desired  the ones the member should have
     * @return bool|null whether anything had to change; null when the account is not in the guild
     */
    private function applyManagedRoles(string $guildId, string $discordUserId, array $managed, array $desired): ?bool
    {
        $member = $this->client->getGuildMember($guildId, $discordUserId);
        if ($member === null) {
            return null;
        }

        /** @var list<string> $current */
        $current = array_values((array) ($member['roles'] ?? []));

        $kept = config('discord.preserve_unmapped_roles') ? array_diff($current, $managed) : [];
        $final = array_values(array_unique([...$kept, ...$desired]));

        if (array_diff($final, $current) === [] && array_diff($current, $final) === []) {
            return false;
        }

        // Before the write: Discord can report it back before it answers us.
        DiscordRoleEcho::expect($guildId, $discordUserId, $final);

        try {
            $this->client->modifyGuildMemberRoles($guildId, $discordUserId, $final);
        } catch (\Throwable $exception) {
            DiscordRoleEcho::forget($guildId, $discordUserId);

            throw $exception;
        }

        return true;
    }

    private function finish(Model $user, RoleSyncResult $result, bool $dryRun = false): RoleSyncResult
    {
        if (! $dryRun) {
            $this->recordSyncState($user, $result);
        }

        return $result;
    }

    private function staleHours(): int
    {
        return (int) config('discord.stale_sync_hours', 24);
    }

    /**
     * @return Builder<Model>
     */
    private function linkedAccounts(): Builder
    {
        $socialClass = config('discord.social_account_model');

        return $socialClass::query()->where('provider', (string) config('discord.social_provider'));
    }

    /**
     * Compared in the database: a list of ids passed back to it stops working at 65,535 members.
     *
     * @return Builder<Model>
     */
    private function staleLinkedAccounts(\DateTimeInterface $threshold): Builder
    {
        return $this->linkedAccounts()->whereNotIn(
            'user_id',
            DiscordUserSyncState::query()->select('user_id')->where('last_synced_at', '>=', $threshold),
        );
    }

    /**
     * @param  Builder<Model>  $accounts
     * @param  array<string, mixed>  $meta
     * @return array{queued: int, processed: int}
     */
    private function dispatchInBulk(Builder $accounts, string $trigger, array $meta = []): array
    {
        $meta['mode'] = 'queued';
        $counts = ['queued' => 0, 'processed' => 0];
        $userClass = (string) config('discord.user_model');
        $perMinute = max(1, (int) config('discord.api_rate_limit_per_minute', 50));

        return $this->recordRun($trigger, $meta, $counts, function () use ($accounts, &$counts, $userClass, $perMinute) {
            $accounts->chunkById($this->chunkSize(), function ($chunk) use (&$counts, $userClass, $perMinute) {
                foreach ($chunk as $account) {
                    // Spread over the time the rate limit needs anyway, so that the jobs do not all wake up just to be put back.
                    // Fifteen minutes is the longest delay every queue driver takes.
                    $delay = min(900, intdiv($counts['queued'], $perMinute) * 60);

                    dispatch(new SyncUserDiscordRolesJob((int) $account->getAttribute('user_id'), $userClass))->delay($delay);
                    $counts['processed']++;
                    $counts['queued']++;
                }
            });
        }, function () use (&$counts, $meta) {
            return [
                'users_processed' => $counts['processed'],
                'users_synced' => $counts['queued'],
                'meta' => [...$meta, 'jobs_dispatched' => $counts['queued']],
            ];
        });
    }

    /**
     * @param  Builder<Model>  $accounts
     * @param  array<string, mixed>  $meta
     * @return array{synced: int, skipped: int, failed: int, processed: int}
     */
    private function syncInBulk(Builder $accounts, bool $dryRun, string $trigger, array $meta = []): array
    {
        if ($dryRun) {
            $meta['dry_run'] = true;
        }

        $counts = ['synced' => 0, 'skipped' => 0, 'failed' => 0, 'processed' => 0];
        /** @var class-string<Model> $userClass */
        $userClass = config('discord.user_model');

        return $this->recordRun($trigger, $meta, $counts, function () use ($accounts, &$counts, $userClass, $dryRun) {
            $accounts->chunkById($this->chunkSize(), function ($chunk) use (&$counts, $userClass, $dryRun) {
                foreach ($userClass::query()->findMany($chunk->pluck('user_id')) as $user) {
                    $counts['processed']++;

                    try {
                        $status = $this->syncUser($user, $dryRun)->status;
                    } catch (DiscordApiException $exception) {
                        // One member's failure is theirs. These are everybody's: no answer, a refused token, a rate limit.
                        if (in_array($exception->status, [0, 401, 429], true)) {
                            throw $exception;
                        }

                        $status = 'failed';
                    }

                    match ($status) {
                        'synced' => $counts['synced']++,
                        'skipped' => $counts['skipped']++,
                        default => $counts['failed']++,
                    };
                }
            });
        }, function () use (&$counts) {
            return [
                'users_processed' => $counts['processed'],
                'users_synced' => $counts['synced'],
                'users_skipped' => $counts['skipped'],
                'users_failed' => $counts['failed'],
            ];
        });
    }

    /**
     * Run bulk work inside a row of discord_sync_runs that says how it went.
     *
     * @template TCounts of array<string, int>
     *
     * @param  array<string, mixed>  $meta
     * @param  TCounts  $counts  filled in by $work
     * @param  callable(): array<string, mixed>  $summary
     * @return TCounts
     */
    private function recordRun(string $trigger, array $meta, array &$counts, callable $work, callable $summary): array
    {
        $run = DiscordSyncRun::query()->create([
            'trigger' => $trigger,
            'status' => DiscordSyncRun::STATUS_RUNNING,
            'meta' => $meta === [] ? null : $meta,
        ]);

        try {
            $work();
        } catch (\Throwable $exception) {
            $run->fill([
                ...$summary(),
                'status' => DiscordSyncRun::STATUS_FAILED,
                'error' => $exception->getMessage(),
                'finished_at' => now(),
            ])->save();

            throw $exception;
        }

        $run->fill([...$summary(), 'status' => DiscordSyncRun::STATUS_OK, 'finished_at' => now()])->save();

        return $counts;
    }

    private function chunkSize(): int
    {
        return max(1, (int) config('discord.role_sync_chunk_size', 100));
    }

    private function recordSyncState(Model $user, RoleSyncResult $result): void
    {
        DiscordUserSyncState::query()->updateOrCreate(
            ['user_id' => $user->getKey()],
            [
                'last_status' => $result->status,
                'last_message' => $result->message,
                'last_synced_at' => now(),
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function managedDiscordRoleIds(): array
    {
        return DiscordRoleMapping::query()->where('sync_to_discord', true)->pluck('discord_role_id')->all();
    }

    /**
     * @return list<string>
     */
    private function desiredDiscordRoleIds(Model $user): array
    {
        if (! method_exists($user, 'getRoleNames')) {
            return [];
        }

        return DiscordRoleMapping::query()
            ->where('sync_to_discord', true)
            ->whereIn('spatie_role_name', $user->getRoleNames()->all())
            ->pluck('discord_role_id')
            ->all();
    }
}
