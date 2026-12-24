<?php

namespace MetaForge\Discord\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use MetaForge\Discord\Contracts\DiscordNotifiableNotification;
use MetaForge\Discord\Jobs\NotifyDiscordSupportTicketJob;
use MetaForge\Discord\Jobs\SendDiscordNotificationJob;
use MetaForge\Discord\Jobs\SyncUserDiscordRolesJob;
use MetaForge\Discord\Models\DiscordNotificationPreference;
use MetaForge\Discord\Models\DiscordSupportTicketThread;
use MetaForge\Discord\Models\DiscordSyncFailure;
use MetaForge\Discord\Models\DiscordUserSyncState;
use MetaForge\Discord\Notifications\Channels\DiscordWebhookChannel;
use MetaForge\Discord\Services\DiscordApiException;
use MetaForge\Discord\Services\DiscordOutboundMessenger;
use MetaForge\Discord\Services\DiscordSyncFailureService;
use MetaForge\Discord\Support\SupportTicketMirrorPayload;
use MetaForge\Discord\Tests\TestCase;
use MetaForge\Discord\Tests\TestUser;

class QueuedDeliveryTest extends TestCase
{
    private const API = 'https://discord.com/api/v10';

    private const WEBHOOK = 'https://discord.com/api/webhooks/1/SECRET-TOKEN';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('discord.bot_token', 'test-token');

        Schema::create('jobs', function ($table) {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        config()->set('queue.failed.driver', 'null');
    }

    public function test_a_burst_above_the_rate_limit_is_done_late_and_not_failed(): void
    {
        config()->set('queue.default', 'database');
        config()->set('discord.api_rate_limit_per_minute', 1);
        Http::fake(['*' => Http::response(['roles' => []])]);
        $this->map('vip', '1');

        // With three attempts, the fifth of these had failed before its turn came.
        foreach (range(900, 905) as $id) {
            dispatch(new SyncUserDiscordRolesJob($this->linkedUser((string) $id)->id, TestUser::class));
        }

        for ($minute = 0; $minute < 10 && DB::table('jobs')->exists(); $minute++) {
            $this->work();
            $this->travel(70)->seconds();
        }

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DiscordSyncFailure::query()->count());
        $this->assertSame(6, DiscordUserSyncState::query()->where('last_status', 'synced')->count());
    }

    public function test_a_role_change_while_a_sync_runs_gets_a_sync_of_its_own(): void
    {
        config()->set('queue.default', 'database');
        $this->map('vip', '1');
        $user = $this->linkedUser('900');
        Http::fake(function () use ($user) {
            SyncUserDiscordRolesJob::dispatchForUser($user);

            return Http::response(['roles' => []]);
        });

        dispatch(new SyncUserDiscordRolesJob($user->id, TestUser::class));
        SyncUserDiscordRolesJob::dispatchForUser($user);
        $this->assertSame(1, DB::table('jobs')->count(), 'One waiting sync is enough.');

        app('queue.worker')->runNextJob('database', 'default', new WorkerOptions);

        $this->assertSame(1, DB::table('jobs')->count(), 'The change during the sync was dropped.');
    }

    public function test_a_message_waits_as_long_as_discord_asks(): void
    {
        config()->set('queue.default', 'database');
        Http::fake(['*' => Http::response([], 429, ['Retry-After' => '45'])]);

        SendDiscordNotificationJob::dispatch(['content' => 'x'], self::WEBHOOK);
        $this->assertStringNotContainsString('SECRET-TOKEN', DB::table('jobs')->value('payload'));
        $this->work();

        $this->assertSame(45, DB::table('jobs')->value('available_at') - now()->getTimestamp());
    }

    public function test_an_answer_that_will_not_change_is_not_asked_for_again(): void
    {
        config()->set('queue.default', 'database');
        Http::fake(['*' => Http::response(['message' => 'Unknown Webhook', 'code' => 10015], 404)]);

        SendDiscordNotificationJob::dispatch(['content' => 'x'], self::WEBHOOK);
        $this->work();

        Http::assertSentCount(1);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_webhooks_address_is_in_no_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out for '.self::WEBHOOK));

        try {
            app(DiscordOutboundMessenger::class)->sendWebhook(self::WEBHOOK, ['content' => 'x']);
            $this->fail('Expected DiscordApiException');
        } catch (DiscordApiException $exception) {
            $this->assertStringNotContainsString('SECRET-TOKEN', (string) $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_the_apps_own_limit_defers_a_message(): void
    {
        config()->set('discord.outbound_rate_limit_per_minute', 1);
        Http::fake(['*' => Http::response(['id' => '1'])]);
        $messenger = app(DiscordOutboundMessenger::class);
        $messenger->sendToChannel('5', ['content' => 'x']);

        try {
            $messenger->sendToChannel('5', ['content' => 'x']);
            $this->fail('Expected DiscordApiException');
        } catch (DiscordApiException $exception) {
            $this->assertTrue($exception->isRateLimited());
            $this->assertGreaterThan(0, $exception->retryAfter);
        }
    }

    public function test_a_personal_notification_goes_to_the_member_and_not_to_the_channel(): void
    {
        config()->set('discord.default_webhook_url', self::WEBHOOK);
        Http::fake([
            self::API.'/users/@me/channels' => Http::response(['id' => '77']),
            self::API.'/channels/77/messages' => Http::response(['id' => '1']),
        ]);

        $this->notifyPersonally($this->optedIn('900'));

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/users/@me/channels' && $request['recipient_id'] === '900');
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/channels/77/messages'
            && $request['content'] === 'Your ticket' && $request['allowed_mentions'] === ['parse' => []]);
    }

    public function test_a_personal_notification_without_an_account_or_refused_goes_nowhere(): void
    {
        config()->set('discord.default_webhook_url', self::WEBHOOK);
        Http::fake([
            self::API.'/users/@me/channels' => Http::response(['id' => '77']),
            self::API.'/channels/77/messages' => Http::response(['message' => 'Cannot send', 'code' => 50007], 403),
        ]);

        $unlinked = TestUser::query()->create(['name' => 'U', 'email' => 'u@example.test']);
        DiscordNotificationPreference::query()->create(['user_id' => $unlinked->id, 'category' => 'support_ticket_reply', 'enabled' => true]);
        $this->notifyPersonally($unlinked);
        Http::assertNothingSent();

        $this->notifyPersonally($this->optedIn('900'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'webhooks'));
    }

    public function test_the_shared_webhook_can_still_be_chosen(): void
    {
        config()->set('discord.default_webhook_url', self::WEBHOOK);
        config()->set('discord.personal_notification_delivery', 'webhook');
        Http::fake();

        $this->notifyPersonally($this->optedIn('900'));

        Http::assertSent(fn (Request $request) => $request->url() === self::WEBHOOK);
    }

    public function test_a_retry_after_a_failed_thread_does_not_post_the_starter_again(): void
    {
        config()->set('discord.support_ticket_channel_id', '5');
        config()->set('discord.support_ticket_thread_per_ticket', true);
        Http::fake([
            self::API.'/channels/5/messages' => Http::response(['id' => '50']),
            self::API.'/channels/5/messages/50/threads' => Http::sequence()
                ->push([], 500)
                ->push(['message' => 'Already created', 'code' => 160004], 400),
            self::API.'/channels/50/messages' => Http::response(['id' => '51']),
        ]);

        try {
            $this->mirrorTicket();
            $this->fail('Expected DiscordApiException');
        } catch (DiscordApiException) {
        }
        $this->mirrorTicket();

        $this->assertSame('50', DiscordSupportTicketThread::query()->sole()->thread_id);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::API.'/channels/5/messages'));
    }

    public function test_a_deleted_thread_is_replaced(): void
    {
        config()->set('discord.support_ticket_channel_id', '5');
        config()->set('discord.support_ticket_thread_per_ticket', true);
        DiscordSupportTicketThread::query()->create(['ticket_id' => 9, 'channel_id' => '5', 'thread_id' => '40', 'starter_message_id' => '40']);
        Http::fake([
            self::API.'/channels/40/messages' => Http::response(['message' => 'Unknown Channel', 'code' => 10003], 404),
            self::API.'/channels/5/messages' => Http::response(['id' => '50']),
            self::API.'/channels/5/messages/50/threads' => Http::response(['id' => '50']),
        ]);

        $this->mirrorTicket();

        $this->assertSame('50', DiscordSupportTicketThread::query()->sole()->thread_id);
    }

    public function test_a_retry_that_fails_at_once_leaves_an_open_failure(): void
    {
        config()->set('queue.default', 'database');
        Http::fake(['*' => Http::response(['message' => 'Missing Permissions', 'code' => 50013], 403)]);
        $this->map('vip', '555');
        $user = $this->linkedUser('900');
        DiscordSyncFailure::record(DiscordSyncFailure::OPERATION_OUTBOUND_ROLE_SYNC, 'x', $user->id, null, '123456789012345678');
        // A worker that is done with the job before dispatch() returns.
        Event::listen(JobQueued::class, fn () => $this->work());

        app(DiscordSyncFailureService::class)->retryUnresolved();

        $this->assertSame(1, DiscordSyncFailure::query()->whereNull('resolved_at')->count());
    }

    private function work(): void
    {
        for ($i = 0; $i < 20; $i++) {
            app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0, maxTries: 3));
        }
    }

    private function mirrorTicket(): void
    {
        app()->call([new NotifyDiscordSupportTicketJob(new SupportTicketMirrorPayload(9, 'opened', 'Help', 'open')), 'handle']);
    }

    private function optedIn(string $discordUserId): TestUser
    {
        $user = $this->linkedUser($discordUserId);
        DiscordNotificationPreference::query()->create(['user_id' => $user->id, 'category' => 'support_ticket_reply', 'enabled' => true]);

        return $user;
    }

    private function notifyPersonally(TestUser $user): void
    {
        app(DiscordWebhookChannel::class)->send($user, new class extends Notification implements DiscordNotifiableNotification
        {
            public function discordNotificationCategory(): string
            {
                return 'support_ticket_reply';
            }

            /** @return array<string, mixed> */
            public function toDiscord(object $notifiable): array
            {
                return ['content' => 'Your ticket', 'username' => 'Support'];
            }
        });
    }
}
