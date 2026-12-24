<?php

namespace MetaForge\Discord\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use MetaForge\Discord\Jobs\RevokeDiscordRolesJob;
use MetaForge\Discord\Jobs\SyncUserDiscordRolesJob;
use MetaForge\Discord\Models\DiscordSyncFailure;
use MetaForge\Discord\Models\DiscordSyncRun;
use MetaForge\Discord\Models\DiscordUserSyncState;
use MetaForge\Discord\Services\DiscordApiException;
use MetaForge\Discord\Services\RoleSyncService;
use MetaForge\Discord\Tests\TestCase;
use MetaForge\Discord\Tests\TestSocialAccount;
use MetaForge\Discord\Tests\TestUser;
use Spatie\Permission\Models\Role;

class OutboundRoleSyncTest extends TestCase
{
    private const MEMBER = 'https://discord.com/api/v10/guilds/123456789012345678/members/';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Before the package boots, as on a real site: that is when it decides whether to follow role changes.
        $app['config']->set('discord.bot_token', 'test-token');
    }

    public function test_changing_a_users_roles_queues_a_sync(): void
    {
        $this->map('moderator', '111');
        $user = $this->linkedUser('900');

        Bus::fake([SyncUserDiscordRolesJob::class]);
        $user->assignRole('moderator');
        Bus::assertDispatchedTimes(SyncUserDiscordRolesJob::class, 1);

        // A faked job never starts, so it keeps its unique lock until that runs out.
        $this->travel(7)->hours();
        Bus::fake([SyncUserDiscordRolesJob::class]);
        $user->removeRole('moderator');
        Bus::assertDispatched(SyncUserDiscordRolesJob::class, fn (SyncUserDiscordRolesJob $job) => $job->userId === $user->id);
    }

    public function test_losing_the_last_mapped_role_takes_the_discord_role(): void
    {
        Http::fake([self::MEMBER.'900' => Http::sequence()->push(['roles' => ['111', '777']])->push([])]);
        $this->map('moderator', '111');

        $this->assertSame('synced', app(RoleSyncService::class)->syncUser($this->linkedUser('900'))->status);

        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && $request['roles'] === ['777']);
    }

    public function test_nothing_is_written_when_the_member_is_up_to_date(): void
    {
        Http::fake([self::MEMBER.'900' => Http::response(['roles' => ['777', '111']])]);
        $this->map('moderator', '111');
        $user = $this->linkedUser('900');
        TestUser::withoutEvents(fn () => $user->roles()->attach($this->roleId('moderator')));

        $this->assertSame('synced', app(RoleSyncService::class)->syncUser($user->fresh())->status);
        Http::assertSentCount(1);
    }

    public function test_a_user_outside_the_guild_is_skipped_and_is_no_failure(): void
    {
        Http::fake([self::MEMBER.'*' => Http::response(['message' => 'Unknown Member', 'code' => 10007], 404)]);
        $this->map('moderator', '111');
        $user = $this->linkedUser('900');

        dispatch_sync(new SyncUserDiscordRolesJob($user->id, TestUser::class));

        $this->assertDatabaseHas('discord_user_sync_states', ['user_id' => $user->id, 'last_status' => 'skipped']);
        $this->assertSame(0, DiscordSyncFailure::query()->count());
    }

    public function test_a_wrong_guild_is_not_taken_for_an_absent_member(): void
    {
        Http::fake([self::MEMBER.'*' => Http::response(['message' => 'Unknown Guild', 'code' => 10004], 404)]);
        $this->map('moderator', '111');

        $this->expectException(DiscordApiException::class);
        app(RoleSyncService::class)->syncUser($this->linkedUser('900'));
    }

    public function test_a_dry_run_leaves_no_trace_that_hides_a_stale_user(): void
    {
        Http::fake();
        $this->map('moderator', '111');
        $this->linkedUser('900');
        $sync = app(RoleSyncService::class);

        $this->assertSame(1, $sync->syncStaleUsers(dryRun: true)['synced']);

        Http::assertNothingSent();
        $this->assertSame(0, DiscordUserSyncState::query()->count());
        $this->assertSame(1, $sync->staleLinkedUserCount());
    }

    public function test_one_members_failure_does_not_end_a_bulk_run(): void
    {
        Http::fake([
            self::MEMBER.'900' => Http::response(['message' => 'Missing Permissions', 'code' => 50013], 403),
            self::MEMBER.'901' => Http::response(['roles' => []]),
        ]);
        $this->map('moderator', '111');
        $this->linkedUser('900');
        $this->linkedUser('901');

        $counts = app(RoleSyncService::class)->syncAllUsers();

        $this->assertSame(['synced' => 1, 'skipped' => 0, 'failed' => 1, 'processed' => 2], $counts);
        $run = DiscordSyncRun::query()->sole();
        $this->assertSame([DiscordSyncRun::STATUS_OK, 2, 1], [$run->status, $run->users_processed, $run->users_failed]);
    }

    public function test_bulk_dispatch_is_spread_over_the_rate_limit_and_counted(): void
    {
        Bus::fake([SyncUserDiscordRolesJob::class]);
        config()->set('discord.api_rate_limit_per_minute', 2);
        config()->set('discord.role_sync_chunk_size', 2);
        foreach (range(900, 904) as $id) {
            $this->linkedUser((string) $id);
        }

        $this->assertSame(['queued' => 5, 'processed' => 5], app(RoleSyncService::class)->dispatchStaleSyncJobs());

        $this->assertSame([0, 0, 60, 60, 120], Bus::dispatched(SyncUserDiscordRolesJob::class)->pluck('delay')->all());
        $this->assertSame(5, DiscordSyncRun::query()->sole()->meta['jobs_dispatched']);
    }

    public function test_linking_and_unlinking_an_account_follow_the_link(): void
    {
        Bus::fake([SyncUserDiscordRolesJob::class, RevokeDiscordRolesJob::class]);
        $user = TestUser::query()->create(['name' => 'L', 'email' => 'l@example.test']);

        $account = TestSocialAccount::query()->create(['user_id' => $user->id, 'provider' => 'discord', 'provider_id' => '900']);
        Bus::assertDispatchedTimes(SyncUserDiscordRolesJob::class, 1);
        Bus::assertNotDispatched(RevokeDiscordRolesJob::class);

        $account->update(['provider_id' => '901']);
        Bus::assertDispatched(RevokeDiscordRolesJob::class, fn ($job) => $job->discordUserId === '900');

        $account->delete();
        Bus::assertDispatched(RevokeDiscordRolesJob::class, fn ($job) => $job->discordUserId === '901');

        TestSocialAccount::query()->create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => '1'])->delete();
        Bus::assertDispatchedTimes(RevokeDiscordRolesJob::class, 2);
    }

    public function test_deleting_a_user_takes_the_roles_of_their_discord_account(): void
    {
        Bus::fake([RevokeDiscordRolesJob::class]);
        $this->linkedUser('900')->delete();

        Bus::assertDispatched(RevokeDiscordRolesJob::class, fn ($job) => $job->discordUserId === '900');
    }

    public function test_revoking_leaves_an_account_that_is_linked_again_alone(): void
    {
        Http::fake([self::MEMBER.'*' => Http::sequence()->push(['roles' => ['111', '777']])->push([])]);
        $this->map('moderator', '111');
        $sync = app(RoleSyncService::class);

        $this->linkedUser('900');
        $this->assertSame('skipped', $sync->revokeManagedRoles('900')->status);
        Http::assertNothingSent();

        $this->assertSame('synced', $sync->revokeManagedRoles('901')->status);
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && $request['roles'] === ['777']);
    }

    private function roleId(string $name): int
    {
        return (int) Role::findByName($name)->getKey();
    }
}
