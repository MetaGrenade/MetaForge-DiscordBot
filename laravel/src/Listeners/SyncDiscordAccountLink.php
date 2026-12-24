<?php

namespace MetaForge\Discord\Listeners;

use Illuminate\Database\Eloquent\Model;
use MetaForge\Discord\Jobs\RevokeDiscordRolesJob;
use MetaForge\Discord\Jobs\SyncUserDiscordRolesJob;
use MetaForge\Discord\Services\DiscordMemberLookupService;
use MetaForge\Discord\Support\DiscordSnowflake;

/**
 * Follows the link between a user and a Discord account: linking one gives it the user's roles, and unlinking it, or deleting the user,
 * takes them back.
 */
class SyncDiscordAccountLink
{
    public function __construct(
        private readonly DiscordMemberLookupService $members,
    ) {}

    public function linked(Model $account): void
    {
        if (! $this->isDiscord($account)) {
            return;
        }

        dispatch(new SyncUserDiscordRolesJob((int) $account->getAttribute('user_id'), (string) config('discord.user_model')))
            ->afterCommit();
    }

    public function changed(Model $account): void
    {
        if (! $this->isDiscord($account) || ! $account->wasChanged(['provider_id', 'user_id'])) {
            return;
        }

        if ($account->wasChanged('provider_id')) {
            $this->revoke($account->getOriginal('provider_id'));
        }

        $this->linked($account);
    }

    public function unlinked(Model $account): void
    {
        if ($this->isDiscord($account)) {
            $this->revoke($account->getAttribute('provider_id'));
        }
    }

    /**
     * Before the user goes: the database takes the linked account with them, which raises no event of its own.
     */
    public function userDeleting(Model $user): void
    {
        if ($this->isActive()) {
            $this->revoke($this->members->discordIdForUser($user->getKey()));
        }
    }

    private function revoke(mixed $discordUserId): void
    {
        if (config('discord.revoke_roles_on_unlink', true) && DiscordSnowflake::isValid($discordUserId)) {
            // The job does nothing while the account is still linked, so give the deletion time to finish.
            RevokeDiscordRolesJob::dispatch($discordUserId)->afterCommit()->delay(10);
        }
    }

    private function isDiscord(Model $account): bool
    {
        return $this->isActive() && $account->getAttribute('provider') === config('discord.social_provider');
    }

    private function isActive(): bool
    {
        return config('discord.role_sync_enabled') && (string) config('discord.bot_token') !== '';
    }
}
