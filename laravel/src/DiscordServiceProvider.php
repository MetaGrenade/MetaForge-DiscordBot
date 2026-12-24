<?php

namespace MetaForge\Discord;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use MetaForge\Discord\Console\Commands\DiscordPingCommand;
use MetaForge\Discord\Console\Commands\PruneDiscordRecordsCommand;
use MetaForge\Discord\Console\Commands\RetryDiscordFailuresCommand;
use MetaForge\Discord\Console\Commands\SyncDiscordRolesCommand;
use MetaForge\Discord\Console\Commands\SyncForumRssToDiscordCommand;
use MetaForge\Discord\Http\Middleware\VerifyDiscordBotRequest;
use MetaForge\Discord\Listeners\QueueDiscordRoleSync;
use MetaForge\Discord\Listeners\QueueForumDiscordCrosspost;
use MetaForge\Discord\Listeners\QueueModerationDiscordNotification;
use MetaForge\Discord\Listeners\QueueSupportTicketDiscordNotification;
use MetaForge\Discord\Listeners\SyncDiscordAccountLink;
use MetaForge\Discord\Services\DiscordApiClient;
use MetaForge\Discord\Services\DiscordInboundRoleSyncService;
use MetaForge\Discord\Services\DiscordMemberLookupService;
use MetaForge\Discord\Services\DiscordNotificationPreferenceService;
use MetaForge\Discord\Services\DiscordOutboundMessenger;
use MetaForge\Discord\Services\DiscordStaffAccessService;
use MetaForge\Discord\Services\DiscordSyncFailureService;
use MetaForge\Discord\Services\ForumCrosspostService;
use MetaForge\Discord\Services\ModerationEventExtractor;
use MetaForge\Discord\Services\ModerationMirrorService;
use MetaForge\Discord\Services\RoleSyncService;
use MetaForge\Discord\Services\SupportTicketEventExtractor;
use MetaForge\Discord\Services\SupportTicketMirrorService;
use MetaForge\Discord\Services\SupportTicketSummaryService;
use MetaForge\Discord\Services\WelcomeMessageService;
use MetaForge\Discord\Support\DiscordGuildResolver;

class DiscordServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/discord.php', 'discord');

        $this->app->singleton(DiscordApiClient::class, fn () => DiscordApiClient::fromConfig());
        $this->app->singleton(RoleSyncService::class);
        $this->app->singleton(DiscordInboundRoleSyncService::class);
        $this->app->singleton(DiscordNotificationPreferenceService::class);
        $this->app->singleton(DiscordMemberLookupService::class);
        $this->app->singleton(DiscordOutboundMessenger::class);
        $this->app->singleton(SupportTicketEventExtractor::class);
        $this->app->singleton(SupportTicketMirrorService::class);
        $this->app->singleton(SupportTicketSummaryService::class);
        $this->app->singleton(ModerationEventExtractor::class);
        $this->app->singleton(ModerationMirrorService::class);
        $this->app->singleton(ForumCrosspostService::class);
        $this->app->singleton(WelcomeMessageService::class);
        $this->app->singleton(DiscordStaffAccessService::class);
        $this->app->singleton(DiscordSyncFailureService::class);
        $this->app->singleton(DiscordGuildResolver::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/discord.php' => config_path('discord.php'),
        ], 'metaforge-discord-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->loadRoutesFrom(__DIR__.'/../routes/discord.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                DiscordPingCommand::class,
                SyncDiscordRolesCommand::class,
                SyncForumRssToDiscordCommand::class,
                RetryDiscordFailuresCommand::class,
                PruneDiscordRecordsCommand::class,
            ]);
        }

        $this->followRoleChanges();
        $this->followAccountLinks();

        foreach ((array) config('discord.support_ticket_event_classes', []) as $eventClass) {
            if (is_string($eventClass) && $eventClass !== '' && class_exists($eventClass)) {
                Event::listen($eventClass, QueueSupportTicketDiscordNotification::class);
            }
        }

        foreach ((array) config('discord.moderation_event_classes', []) as $eventClass) {
            if (is_string($eventClass) && $eventClass !== '' && class_exists($eventClass)) {
                Event::listen($eventClass, QueueModerationDiscordNotification::class);
            }
        }

        foreach ((array) config('discord.forum_crosspost_event_classes', []) as $eventClass) {
            if (is_string($eventClass) && $eventClass !== '' && class_exists($eventClass)) {
                Event::listen($eventClass, QueueForumDiscordCrosspost::class);
            }
        }

        RateLimiter::for('discord-api', function () {
            return Limit::perMinute((int) config('discord.api_rate_limit_per_minute', 50));
        });

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('discord.bot', VerifyDiscordBotRequest::class);

        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $this->schedule($schedule));
    }

    /**
     * Spatie raises its role events only when `permission.events_enabled` says so, and ships with that off. Without them a role that is
     * given or taken in the app reaches Discord with the next stale sync, up to a day later. A site without a bot is left as it is.
     */
    private function followRoleChanges(): void
    {
        foreach (['RoleAttachedEvent', 'RoleDetachedEvent'] as $event) {
            Event::listen('Spatie\\Permission\\Events\\'.$event, QueueDiscordRoleSync::class);
        }

        $this->app->booted(function () {
            if (config('discord.role_sync_on_change', true)
                && config('discord.role_sync_enabled')
                && (string) config('discord.bot_token') !== '') {
                config(['permission.events_enabled' => true]);
            }
        });
    }

    private function followAccountLinks(): void
    {
        $account = config('discord.social_account_model');
        $user = config('discord.user_model');

        foreach (['created' => 'linked', 'updated' => 'changed', 'deleted' => 'unlinked'] as $event => $method) {
            Event::listen("eloquent.{$event}: {$account}", [SyncDiscordAccountLink::class, $method]);
        }

        Event::listen("eloquent.deleting: {$user}", [SyncDiscordAccountLink::class, 'userDeleting']);
    }

    private function schedule(Schedule $schedule): void
    {
        if (config('discord.schedule_stale_sync', true)) {
            $schedule->command('discord:sync-roles --stale')
                ->hourly()
                ->when(fn () => config('discord.role_sync_enabled') && (string) config('discord.bot_token') !== '')
                ->withoutOverlapping()
                ->onOneServer();
        }

        if (config('discord.schedule_forum_rss_sync', true)) {
            $schedule->command('discord:forum-rss-sync')
                ->everyFifteenMinutes()
                ->when(fn () => config('discord.forum_crosspost_enabled') && (string) config('discord.forum_rss_url') !== '')
                ->withoutOverlapping()
                ->onOneServer();
        }

        if (config('discord.schedule_prune', true)) {
            $schedule->command('discord:prune')->daily()->withoutOverlapping()->onOneServer();
        }
    }
}
