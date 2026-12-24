<?php

namespace MetaForge\Discord\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;
use MetaForge\Discord\Models\DiscordSyncFailure;
use MetaForge\Discord\Models\DiscordSyncRun;
use MetaForge\Discord\Services\DiscordStaffAccessService;
use MetaForge\Discord\Tests\TestCase;
use MetaForge\Discord\Tests\TestSupportTicket;
use MetaForge\Discord\Tests\TestUser;
use Spatie\Permission\Models\Role;

class StaffToolsTest extends TestCase
{
    public function test_ticket_summary_says_what_the_ticket_is_about(): void
    {
        Schema::create('test_support_tickets', function ($table) {
            $table->id();
            $table->string('subject');
            $table->string('status');
            $table->string('priority')->nullable();
            $table->text('body')->nullable();
        });
        TestSupportTicket::query()->create([
            'subject' => "Billing [click](https://evil.test)\n@everyone", 'status' => 'open', 'priority' => 'high', 'body' => 'private words',
        ]);
        config()->set('discord.support_ticket_model', TestSupportTicket::class);
        config()->set('discord.support_ticket_url_template', 'https://site.test/tickets/{id}');
        config()->set('discord.support_staff_discord_role_ids', ['55']);

        $ask = fn (int $id, string $role) => $this->signedPost('/discord/bot/support-tickets/summary', [
            'discord_user_id' => '1', 'ticket_id' => $id, 'member_role_ids' => [$role],
        ]);

        $ask(1, '56')->assertForbidden();
        $ask(2, '55')->assertNotFound();
        $summary = $ask(1, '55')->assertOk()->json('summary');

        $this->assertSame(
            "**Ticket #1**: Billing \\[click\\]\\(https\\://evil.test\\) @everyone\nStatus: open\nPriority: high\n<https://site.test/tickets/1>",
            $summary,
        );
    }

    public function test_the_apps_permission_decides_who_is_staff(): void
    {
        Role::findOrCreate('moderator');
        $this->linkedUser('900')->assignRole('moderator');
        $staff = app(DiscordStaffAccessService::class);

        // Nobody has "support.acp.view" here, whatever their role is called.
        $this->assertFalse($staff->canAccessSupportTools('900', []));

        config()->set('discord.support_staff_permissions', []);
        $this->assertTrue($staff->canAccessSupportTools('900', []));
        $this->assertFalse($staff->canAccessSupportTools('901', []));
    }

    public function test_a_mapping_is_refused_when_it_is_taken_malformed_or_everyone(): void
    {
        $this->actingAs(TestUser::query()->create(['name' => 'S', 'email' => 's@example.test']));
        $mapping = $this->map('vip', '555');
        $create = fn (string $role, string $id) => $this->postJson('/discord/admin/role-mappings', [
            'spatie_role_name' => $role, 'discord_role_id' => $id,
        ]);

        $create('vip', '556')->assertJsonValidationErrorFor('spatie_role_name');
        $create('other', '555')->assertJsonValidationErrorFor('discord_role_id');
        $create('other', '1/../2')->assertJsonValidationErrorFor('discord_role_id');
        $create('other', '123456789012345678')->assertJsonValidationErrorFor('discord_role_id');
        $create('other', '556')->assertCreated();

        $this->putJson('/discord/admin/role-mappings/'.$mapping->id, ['spatie_role_name' => 'vip', 'discord_role_id' => '555'])->assertOk();
        $this->putJson('/discord/admin/role-mappings/'.$mapping->id, ['discord_role_id' => '556'])->assertUnprocessable();
    }

    public function test_status_says_whether_the_bot_is_there(): void
    {
        $this->actingAs(TestUser::query()->create(['name' => 'S', 'email' => 's@example.test']));
        $online = fn () => $this->getJson('/discord/admin/sync/status')->assertOk()->json('bot.online');

        $this->assertFalse($online());
        $this->signedPost('/discord/bot/events', ['type' => 'bot.heartbeat'])->assertOk();
        $this->assertTrue($online());
        $this->travel(11)->minutes();
        $this->assertFalse($online());
    }

    public function test_a_member_that_keeps_failing_has_one_open_failure(): void
    {
        $record = fn (int $user) => DiscordSyncFailure::record(DiscordSyncFailure::OPERATION_OUTBOUND_ROLE_SYNC, 'x', $user);
        $record(1);
        $record(1);
        $record(2);

        $this->assertSame([1 => 2, 2 => 1], DiscordSyncFailure::query()->pluck('attempts', 'user_id')->all());

        DiscordSyncFailure::resolveOpen(DiscordSyncFailure::OPERATION_OUTBOUND_ROLE_SYNC, 1);
        $record(1);
        $this->assertSame(3, DiscordSyncFailure::query()->count());
    }

    public function test_prune_deletes_what_is_old_and_settled(): void
    {
        $run = fn (string $status, int $days) => DiscordSyncRun::query()->forceCreate([
            'trigger' => 'command', 'status' => $status, 'created_at' => now()->subDays($days),
        ]);
        $run('ok', 40);
        $recent = $run('ok', 1);
        $stuck = $run('running', 2);
        $open = DiscordSyncFailure::record(DiscordSyncFailure::OPERATION_OUTBOUND_ROLE_SYNC, 'open', 1);
        DiscordSyncFailure::record(DiscordSyncFailure::OPERATION_OUTBOUND_ROLE_SYNC, 'done', 2)
            ->forceFill(['resolved_at' => now()->subDays(40)])->save();

        $this->artisan('discord:prune')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$recent->id, $stuck->id], DiscordSyncRun::query()->pluck('id')->all());
        $this->assertSame('failed', $stuck->fresh()->status);
        $this->assertSame([$open->id], DiscordSyncFailure::query()->pluck('id')->all());
    }

    public function test_the_schedule_is_registered(): void
    {
        $commands = collect(app(Schedule::class)->events())->pluck('command')->implode(' ');

        foreach (['discord:sync-roles --stale', 'discord:forum-rss-sync', 'discord:prune'] as $command) {
            $this->assertStringContainsString($command, $commands);
        }
    }
}
