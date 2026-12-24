<?php

namespace MetaForge\Discord\Tests\Feature;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use MetaForge\Discord\Jobs\ApplyDiscordInboundRolesJob;
use MetaForge\Discord\Jobs\SyncUserDiscordRolesJob;
use MetaForge\Discord\Models\DiscordGuild;
use MetaForge\Discord\Models\DiscordRoleMapping;
use MetaForge\Discord\Models\DiscordSyncFailure;
use MetaForge\Discord\Models\DiscordSyncRun;
use MetaForge\Discord\Services\DiscordInboundRoleSyncService;
use MetaForge\Discord\Services\DiscordSyncFailureService;
use MetaForge\Discord\Services\RoleSyncService;
use MetaForge\Discord\Tests\TestCase;

class InboundRoleSyncOrderingTest extends TestCase
{
    private const GUILD = '123456789012345678';

    public function test_only_the_roles_that_changed_are_applied(): void
    {
        $this->map('vip', '1', fromDiscord: true);
        $this->map('booster', '2', fromDiscord: true);
        $user = $this->linkedUser('900');
        // Given in the app a moment ago; Discord does not know yet.
        $user->assignRole('vip');

        app(DiscordInboundRoleSyncService::class)->applyMemberRoles('900', ['2'], self::GUILD, []);

        $this->assertEqualsCanonicalizing(['vip', 'booster'], $user->fresh()->getRoleNames()->all());
    }

    public function test_our_own_update_reported_back_gives_nothing(): void
    {
        config()->set('discord.bot_token', 'test-token');
        Http::fake(['*' => Http::sequence()->push(['roles' => []])->push([])]);
        $this->map('moderator', '1', fromDiscord: true);
        $user = $this->linkedUser('900');
        $user->assignRole('moderator');
        app(RoleSyncService::class)->syncUser($user);

        // Demoted before Discord's report of the promotion is handled. The gateway lists @everyone, whose id is the guild's.
        $user->removeRole('moderator');
        $inbound = app(DiscordInboundRoleSyncService::class);
        $inbound->applyMemberRoles('900', [self::GUILD, '1'], self::GUILD, [self::GUILD]);
        $this->assertFalse($user->fresh()->hasRole('moderator'));

        // The next report of the same roles is somebody's own doing.
        $inbound->applyMemberRoles('900', [self::GUILD, '1'], self::GUILD, [self::GUILD]);
        $this->assertTrue($user->fresh()->hasRole('moderator'));
    }

    public function test_an_older_report_handled_last_does_not_undo_the_newer(): void
    {
        $this->map('moderator', '1', fromDiscord: true);
        $user = $this->linkedUser('900');
        $user->assignRole('moderator');
        Bus::fake([ApplyDiscordInboundRolesJob::class]);
        $now = (int) now()->getTimestampMs();

        $this->event('guild.member.update', ['roles' => ['1'], 'previous_roles' => []], $now - 2000);
        $this->event('guild.member.update', ['roles' => [], 'previous_roles' => ['1']], $now - 1000);

        [$given, $taken] = Bus::dispatched(ApplyDiscordInboundRolesJob::class)->all();
        app()->call([$taken, 'handle']);
        app()->call([$given, 'handle']);

        $this->assertFalse($user->fresh()->hasRole('moderator'));
    }

    public function test_leaving_the_server_takes_the_roles_that_came_from_it(): void
    {
        $this->map('vip', '1', fromDiscord: true);
        $this->map('author', '2');
        $user = $this->linkedUser('900');
        $user->assignRole('vip', 'author');

        $this->event('guild.member.remove', ['previous_roles' => ['1', '2']]);

        $this->assertSame(['author'], $user->fresh()->getRoleNames()->all());
    }

    public function test_joining_the_server_queues_a_sync_for_a_linked_user_only(): void
    {
        Bus::fake([SyncUserDiscordRolesJob::class]);
        $this->linkedUser('900');

        $this->event('guild.member.add', ['discord_user_id' => '901']);
        Bus::assertNotDispatched(SyncUserDiscordRolesJob::class);

        $this->event('guild.member.add', []);
        Bus::assertDispatchedTimes(SyncUserDiscordRolesJob::class, 1);
    }

    public function test_an_event_without_roles_or_from_a_strange_guild_is_ignored(): void
    {
        Bus::fake([ApplyDiscordInboundRolesJob::class]);

        $this->event('guild.member.update', []);
        $this->event('guild.member.update', ['roles' => [], 'guild_id' => '999']);
        $this->event('guild.member.update', ['roles' => [], 'discord_user_id' => '../1']);
        config()->set('discord.guild_id', '');
        $this->event('guild.member.update', ['roles' => []]);

        Bus::assertNotDispatched(ApplyDiscordInboundRolesJob::class);
    }

    public function test_an_event_that_is_sent_again_is_handled_once_and_stores_no_run(): void
    {
        Bus::fake([ApplyDiscordInboundRolesJob::class]);

        foreach ([1, 2] as $_) {
            $this->signedPost('/discord/bot/events', [
                'type' => 'guild.member.update',
                'event_id' => 'same',
                'payload' => ['discord_user_id' => '900', 'guild_id' => self::GUILD, 'roles' => []],
            ])->assertOk();
        }

        Bus::assertDispatchedTimes(ApplyDiscordInboundRolesJob::class, 1);
        $this->assertSame(0, DiscordSyncRun::query()->count());
    }

    public function test_a_secondary_guild_takes_nothing_it_was_not_seen_to_take(): void
    {
        DiscordGuild::query()->create(['guild_id' => '222', 'enabled' => true]);
        $this->map('vip', '1', fromDiscord: true);
        $user = $this->linkedUser('900');
        $user->assignRole('vip');
        $inbound = app(DiscordInboundRoleSyncService::class);

        $this->assertSame('skipped', $inbound->applyMemberRoles('900', [], '222')->status);
        // Registering a second guild does not shut the configured one out.
        $this->assertSame('synced', $inbound->applyMemberRoles('900', ['1'], self::GUILD)->status);
        $this->assertTrue($user->fresh()->hasRole('vip'));
    }

    public function test_a_mapping_of_a_deleted_role_does_not_stop_the_others(): void
    {
        DiscordRoleMapping::query()->create(['spatie_role_name' => 'gone', 'discord_role_id' => '5', 'sync_from_discord' => true]);
        $this->map('vip', '6', fromDiscord: true);
        $user = $this->linkedUser('900');

        app(DiscordInboundRoleSyncService::class)->applyMemberRoles('900', ['5', '6'], self::GUILD);

        $this->assertTrue($user->fresh()->hasRole('vip'));
    }

    public function test_retrying_a_failure_asks_discord_what_is_true_now(): void
    {
        config()->set('discord.bot_token', 'test-token');
        Http::fake(['*/guilds/'.self::GUILD.'/members/900' => Http::response(['roles' => []])]);
        $this->map('moderator', '1', fromDiscord: true);
        $user = $this->linkedUser('900');
        DiscordSyncFailure::record(DiscordSyncFailure::OPERATION_INBOUND_ROLE_SYNC, 'x', null, '900', self::GUILD, [
            'discord_role_ids' => ['1'],
            'previous_role_ids' => [],
        ]);

        $this->assertSame(['retried' => 1, 'skipped' => 0], app(DiscordSyncFailureService::class)->retryUnresolved());

        Http::assertSentCount(1);
        $this->assertFalse($user->fresh()->hasRole('moderator'));
    }

    public function test_a_job_queued_by_the_previous_version_still_runs(): void
    {
        $this->map('vip', '1', fromDiscord: true);
        $user = $this->linkedUser('900');
        $class = ApplyDiscordInboundRolesJob::class;
        $old = sprintf(
            'O:%d:"%s":3:{s:13:"discordUserId";s:3:"900";s:14:"discordRoleIds";a:1:{i:0;s:1:"1";}s:7:"guildId";s:18:"%s";}',
            strlen($class), $class, self::GUILD,
        );

        app()->call([unserialize($old), 'handle']);

        $this->assertTrue($user->fresh()->hasRole('vip'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function event(string $type, array $payload, ?int $occurredAt = null): void
    {
        $this->signedPost('/discord/bot/events', [
            'type' => $type,
            'occurred_at' => $occurredAt,
            'payload' => $payload + ['discord_user_id' => '900', 'guild_id' => self::GUILD],
        ])->assertOk();
    }
}
