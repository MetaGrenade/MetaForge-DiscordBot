<?php

namespace MetaForge\Discord\Listeners;

use Illuminate\Database\Eloquent\Model;
use MetaForge\Discord\Jobs\SyncUserDiscordRolesJob;
use MetaForge\Discord\Support\OutboundDiscordRoleSyncGuard;

class QueueDiscordRoleSync
{
    /**
     * @param  object  $event  one of Spatie's role events, which carry the model whose roles changed
     */
    public function handle(object $event): void
    {
        $model = $event->model ?? null;
        $userClass = (string) config('discord.user_model');

        if (! $model instanceof Model || ! $model instanceof $userClass || $model->getKey() === null) {
            return;
        }

        if (! config('discord.role_sync_enabled') || (string) config('discord.bot_token') === '') {
            return;
        }

        if (OutboundDiscordRoleSyncGuard::isSuppressed((int) $model->getKey())) {
            return;
        }

        SyncUserDiscordRolesJob::dispatchForUser($model);
    }
}
