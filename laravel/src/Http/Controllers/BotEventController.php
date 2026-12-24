<?php

namespace MetaForge\Discord\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use MetaForge\Discord\Jobs\ApplyDiscordInboundRolesJob;
use MetaForge\Discord\Jobs\SendDiscordWelcomeMessageJob;
use MetaForge\Discord\Jobs\SyncUserDiscordRolesJob;
use MetaForge\Discord\Services\DiscordInboundRoleSyncService;
use MetaForge\Discord\Services\DiscordMemberLookupService;
use MetaForge\Discord\Support\DiscordBotPresence;
use MetaForge\Discord\Support\DiscordGuildResolver;
use MetaForge\Discord\Support\DiscordMemberRoleSnapshot;
use MetaForge\Discord\Support\DiscordSnowflake;

class BotEventController
{
    public function __construct(
        private readonly DiscordGuildResolver $guilds,
        private readonly DiscordMemberLookupService $members,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        /** @var array{type: string, event_id?: string|null, occurred_at?: int|null, payload?: array<string, mixed>|null} $data */
        $data = $request->validate([
            'type' => ['required', 'string', 'max:100'],
            'event_id' => ['nullable', 'string', 'max:64'],
            'occurred_at' => ['nullable', 'integer', 'min:0'],
            'payload' => ['nullable', 'array'],
        ]);

        DiscordBotPresence::touch();

        // The bot sends an event again when it did not get our answer, which does not mean that we did not get the event.
        $seenKey = isset($data['event_id']) ? 'discord:bot-event:'.hash('sha256', $data['event_id']) : null;
        if ($seenKey !== null && Cache::has($seenKey)) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        $payload = $data['payload'] ?? [];
        // A clock that runs ahead must not make this report the newest one for good.
        $now = (int) now()->getTimestampMs();
        $occurredAt = min((int) ($data['occurred_at'] ?? $now), $now);

        match ($data['type']) {
            'bot.ready' => Log::info('Discord bot connected', [
                'guild_id' => $payload['guild_id'] ?? null,
                'bot_user' => $payload['bot_user'] ?? null,
            ]),
            'bot.heartbeat' => null,
            'guild.member.add' => $this->handleMemberAdd($payload),
            'guild.member.update' => $this->handleMemberUpdate($payload, $occurredAt),
            'guild.member.remove' => $this->handleMemberRemove($payload, $occurredAt),
            default => Log::debug('Discord bot event received', ['type' => $data['type']]),
        };

        if ($seenKey !== null) {
            Cache::put($seenKey, true, 3600);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleMemberAdd(array $payload): void
    {
        $member = $this->memberOf($payload);
        if ($member === null) {
            return;
        }

        [$discordUserId, $guildId] = $member;

        // Until now there was nobody in the server to give their roles to.
        if ($guildId === $this->guilds->primaryGuildId()) {
            $user = $this->members->findUserByDiscordId($discordUserId);

            if ($user !== null) {
                SyncUserDiscordRolesJob::dispatchForUser($user);
            }
        }

        if (config('discord.welcome_enabled', false)) {
            SendDiscordWelcomeMessageJob::dispatch($discordUserId);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleMemberUpdate(array $payload, int $occurredAt): void
    {
        $member = $this->memberOf($payload);
        $roles = $payload['roles'] ?? null;

        // Without a list this would read as "has no roles", and take away every synced one.
        if ($member === null || ! is_array($roles)) {
            Log::warning('Invalid guild.member.update payload');

            return;
        }

        $this->applyRoles($member, DiscordSnowflake::filter($roles), $this->previousRoles($payload), $occurredAt);
    }

    /**
     * Whoever leaves the server, or is removed from it, no longer has its roles.
     *
     * @param  array<string, mixed>  $payload
     */
    private function handleMemberRemove(array $payload, int $occurredAt): void
    {
        $member = $this->memberOf($payload);

        if ($member === null || ! config('discord.sync_from_discord_on_leave', true)) {
            return;
        }

        $this->applyRoles($member, [], $this->previousRoles($payload), $occurredAt);
    }

    /**
     * @param  array{0: string, 1: string}  $member
     * @param  list<string>  $roleIds
     * @param  list<string>|null  $previousRoleIds
     */
    private function applyRoles(array $member, array $roleIds, ?array $previousRoleIds, int $occurredAt): void
    {
        [$discordUserId, $guildId] = $member;

        if (! config('discord.inbound_sync_queue', true)) {
            app(DiscordInboundRoleSyncService::class)->applyMemberRoles($discordUserId, $roleIds, $guildId, $previousRoleIds);

            return;
        }

        DiscordMemberRoleSnapshot::remember($guildId, $discordUserId, $roleIds, $occurredAt);
        ApplyDiscordInboundRolesJob::dispatch($discordUserId, $roleIds, $guildId, $previousRoleIds, $occurredAt);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>|null
     */
    private function previousRoles(array $payload): ?array
    {
        $previous = $payload['previous_roles'] ?? null;

        return is_array($previous) ? DiscordSnowflake::filter($previous) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string}|null the member and their guild, or null unless both are ids and the guild is ours
     */
    private function memberOf(array $payload): ?array
    {
        $discordUserId = $payload['discord_user_id'] ?? null;
        $guildId = $payload['guild_id'] ?? null;

        if (! DiscordSnowflake::isValid($discordUserId) || ! DiscordSnowflake::isValid($guildId)) {
            return null;
        }

        return $this->guilds->isManagedGuild($guildId) ? [$discordUserId, $guildId] : null;
    }
}
