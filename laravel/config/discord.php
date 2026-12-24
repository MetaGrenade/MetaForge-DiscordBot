<?php

$discordPositiveInt = static function (mixed $value, int $default): int {
    if ($value === null || $value === '') {
        return $default;
    }

    if (! is_numeric($value)) {
        return $default;
    }

    $parsed = (int) $value;

    return $parsed > 0 ? $parsed : $default;
};

return [

    /*
    |--------------------------------------------------------------------------
    | Discord API
    |--------------------------------------------------------------------------
    */

    'bot_token' => env('DISCORD_BOT_TOKEN'),

    'guild_id' => env('DISCORD_GUILD_ID'),

    /*
    |--------------------------------------------------------------------------
    | Multi-guild registry (phase 5 foundation)
    |--------------------------------------------------------------------------
    |
    | Inbound events are accepted for DISCORD_GUILD_ID and for every enabled row
    | of the discord_guilds table, and for no other guild. Outbound role sync
    | uses the primary guild (DISCORD_GUILD_ID, or the row marked is_primary
    | when env is empty).
    |
    */

    'guild_registry_enabled' => (bool) env('DISCORD_GUILD_REGISTRY_ENABLED', false),

    'application_id' => env('DISCORD_APPLICATION_ID'),

    'api_base' => rtrim(env('DISCORD_API_BASE', 'https://discord.com/api/v10'), '/'),

    /*
    |--------------------------------------------------------------------------
    | Bot ↔ Laravel authentication
    |--------------------------------------------------------------------------
    */

    'bot_shared_secret' => env('DISCORD_BOT_SHARED_SECRET'),

    'webhook_max_skew_seconds' => (int) env('DISCORD_WEBHOOK_MAX_SKEW', 300),

    /*
    |--------------------------------------------------------------------------
    | Role sync (Spatie → Discord)
    |--------------------------------------------------------------------------
    */

    'role_sync_enabled' => (bool) env('DISCORD_ROLE_SYNC_ENABLED', true),

    // Sync a user as soon as their roles change. Switches spatie/laravel-permission's role events on while a bot token is set.
    'role_sync_on_change' => (bool) env('DISCORD_ROLE_SYNC_ON_CHANGE', true),

    // Take the mapped Discord roles from an account that is unlinked, or whose user is deleted.
    'revoke_roles_on_unlink' => (bool) env('DISCORD_REVOKE_ROLES_ON_UNLINK', true),

    /*
    |--------------------------------------------------------------------------
    | Role sync (Discord → app, phase 3)
    |--------------------------------------------------------------------------
    |
    | Mappings with sync_from_discord=true mirror Discord role membership into
    | Spatie when guildMemberUpdate is forwarded by the gateway bot.
    |
    | inbound_conflict_policy:
    |   discord_wins — Discord role changes update Spatie for mirrored mappings.
    |   app_wins     — ignore inbound Discord changes (app → Discord only).
    |
    */

    'sync_from_discord_enabled' => (bool) env('DISCORD_SYNC_FROM_DISCORD_ENABLED', true),

    'inbound_conflict_policy' => env('DISCORD_INBOUND_CONFLICT_POLICY', 'discord_wins'),

    // Whoever leaves the server lacks its roles, and loses the site roles that are synced from them.
    'sync_from_discord_on_leave' => (bool) env('DISCORD_SYNC_FROM_DISCORD_ON_LEAVE', true),

    'inbound_sync_queue' => (bool) env('DISCORD_INBOUND_SYNC_QUEUE', true),

    'preserve_unmapped_roles' => (bool) env('DISCORD_PRESERVE_UNMAPPED_ROLES', true),

    'role_sync_chunk_size' => (int) env('DISCORD_ROLE_SYNC_CHUNK_SIZE', 100),

    'api_retry_times' => (int) env('DISCORD_API_RETRY_TIMES', 5),

    'api_timeout' => $discordPositiveInt(env('DISCORD_API_TIMEOUT'), 10),

    'api_connect_timeout' => $discordPositiveInt(env('DISCORD_API_CONNECT_TIMEOUT'), 5),

    'api_retry_max_wait' => $discordPositiveInt(env('DISCORD_API_RETRY_MAX_WAIT'), 5),

    'api_rate_limit_per_minute' => (int) env('DISCORD_API_RATE_LIMIT_PER_MINUTE', 50),

    'stale_sync_hours' => (int) env('DISCORD_STALE_SYNC_HOURS', 24),

    'schedule_stale_sync' => (bool) env('DISCORD_SCHEDULE_STALE_SYNC', true),

    // Days to keep sync runs and resolved failures (discord:prune). 0 keeps them for good.
    'retention_days' => (int) env('DISCORD_RETENTION_DAYS', 30),

    'schedule_prune' => (bool) env('DISCORD_SCHEDULE_PRUNE', true),

    'social_provider' => env('DISCORD_SOCIAL_PROVIDER', 'discord'),

    /*
    |--------------------------------------------------------------------------
    | Default notification webhook (optional)
    |--------------------------------------------------------------------------
    */

    'default_webhook_url' => env('DISCORD_WEBHOOK_URL'),

    /*
    | How a DiscordNotifiableNotification reaches the member who opted in:
    |   dm      — a direct message from the bot to their linked Discord account.
    |   webhook — a post to the default webhook, where everybody in that channel
    |             reads it. Only for a channel where that is acceptable.
    */
    'personal_notification_delivery' => env('DISCORD_PERSONAL_NOTIFICATION_DELIVERY', 'dm'),

    /*
    |--------------------------------------------------------------------------
    | Notification opt-in categories (user settings + DiscordNotifiableNotification)
    |--------------------------------------------------------------------------
    */

    'notification_categories' => [
        'support_ticket_reply' => 'Support ticket replies',
        'order_shipped' => 'Order shipped updates',
        'account_moderation' => 'Account moderation notices',
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP routes (middleware applied in host app context)
    |--------------------------------------------------------------------------
    */

    'admin_route_prefix' => env('DISCORD_ADMIN_ROUTE_PREFIX', 'discord/admin'),

    /*
    | Closed until the host opens them: no app defines the ability "manage-discord"
    | by itself, and an ability nobody defined is refused. Define it, or name your
    | own middleware here. Whatever is listed, a signed-in user is required.
    | See docs/security.md.
    */
    'admin_middleware' => ['web', 'auth', 'can:manage-discord'],

    'user_route_prefix' => env('DISCORD_USER_ROUTE_PREFIX', 'discord/user'),

    'user_middleware' => ['web', 'auth'],

    /*
    |--------------------------------------------------------------------------
    | Support ticket hooks (phase 4 subset)
    |--------------------------------------------------------------------------
    |
    | Fully-qualified event class names from the host MetaForge app. When fired,
    | the ticket's activity is mirrored to the staff channel or webhook below.
    |
    */

    'support_ticket_event_classes' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('DISCORD_SUPPORT_TICKET_EVENT_CLASSES', '')),
    ))),

    'support_ticket_mirror_enabled' => (bool) env('DISCORD_SUPPORT_TICKET_MIRROR_ENABLED', true),

    'support_ticket_channel_id' => env('DISCORD_SUPPORT_TICKET_CHANNEL_ID'),

    'support_ticket_webhook_url' => env('DISCORD_SUPPORT_TICKET_WEBHOOK_URL'),

    'support_ticket_thread_per_ticket' => (bool) env('DISCORD_SUPPORT_TICKET_THREAD_PER_TICKET', false),

    'support_ticket_thread_auto_archive_minutes' => (int) env('DISCORD_SUPPORT_TICKET_THREAD_AUTO_ARCHIVE', 1440),

    // Read by the staff command /ticket.
    'support_ticket_model' => env('DISCORD_SUPPORT_TICKET_MODEL', 'App\\Models\\SupportTicket'),

    'support_ticket_url_template' => env('DISCORD_SUPPORT_TICKET_URL_TEMPLATE'),

    'support_ticket_excerpt_max' => (int) env('DISCORD_SUPPORT_TICKET_EXCERPT_MAX', 280),

    'support_staff_discord_role_ids' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('DISCORD_SUPPORT_STAFF_ROLE_IDS', '')),
    ))),

    // A linked user needs one of these permissions to use the staff commands. Their roles are looked at only when this is empty.
    'support_staff_permissions' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('DISCORD_SUPPORT_STAFF_PERMISSIONS', 'support.acp.view')),
    ))),

    'support_staff_spatie_roles' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('DISCORD_SUPPORT_STAFF_SPATIE_ROLES', 'admin,moderator')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Moderation staff mirror (phase 4)
    |--------------------------------------------------------------------------
    |
    | Host apps dispatch moderation events (see docs/moderation-discord.md).
    | Staff embeds use user IDs only by default — no emails or full reasons.
    |
    */

    'moderation_event_classes' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('DISCORD_MODERATION_EVENT_CLASSES', '')),
    ))),

    'moderation_mirror_enabled' => (bool) env('DISCORD_MODERATION_MIRROR_ENABLED', true),

    'moderation_channel_id' => env('DISCORD_MODERATION_CHANNEL_ID'),

    'moderation_webhook_url' => env('DISCORD_MODERATION_WEBHOOK_URL'),

    'moderation_url_template' => env('DISCORD_MODERATION_URL_TEMPLATE'),

    'moderation_staff_reason_in_embed' => (bool) env('DISCORD_MODERATION_STAFF_REASON_IN_EMBED', false),

    'moderation_reason_excerpt_max' => (int) env('DISCORD_MODERATION_REASON_EXCERPT_MAX', 200),

    'moderation_subject_label_max' => (int) env('DISCORD_MODERATION_SUBJECT_LABEL_MAX', 120),

    /*
    |--------------------------------------------------------------------------
    | Forum / announcement cross-post (phase 4)
    |--------------------------------------------------------------------------
    */

    'forum_crosspost_enabled' => (bool) env('DISCORD_FORUM_CROSSPOST_ENABLED', false),

    'forum_crosspost_channel_id' => env('DISCORD_FORUM_CROSSPOST_CHANNEL_ID'),

    'forum_crosspost_webhook_url' => env('DISCORD_FORUM_CROSSPOST_WEBHOOK_URL'),

    'forum_crosspost_event_classes' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('DISCORD_FORUM_CROSSPOST_EVENT_CLASSES', 'App\\Events\\ForumPostCreated')),
    ))),

    'forum_crosspost_mode' => env('DISCORD_FORUM_CROSSPOST_MODE', 'new_threads'),

    'forum_crosspost_board_slugs' => env('DISCORD_FORUM_CROSSPOST_BOARD_SLUGS'),

    'forum_crosspost_url_template' => env('DISCORD_FORUM_CROSSPOST_URL_TEMPLATE'),

    'forum_rss_url' => env('DISCORD_FORUM_RSS_URL'),

    'schedule_forum_rss_sync' => (bool) env('DISCORD_SCHEDULE_FORUM_RSS_SYNC', true),

    /*
    |--------------------------------------------------------------------------
    | Welcome messages (optional)
    |--------------------------------------------------------------------------
    */

    'welcome_enabled' => (bool) env('DISCORD_WELCOME_ENABLED', false),

    'welcome_channel_id' => env('DISCORD_WELCOME_CHANNEL_ID'),

    'welcome_linked_only' => (bool) env('DISCORD_WELCOME_LINKED_ONLY', true),

    'welcome_message_template' => env(
        'DISCORD_WELCOME_MESSAGE_TEMPLATE',
        'Welcome <@{discord_user_id}> — link your MetaForge account via Discord OAuth on the site.',
    ),

    /*
    |--------------------------------------------------------------------------
    | Outbound Discord posts (webhooks + bot API)
    |--------------------------------------------------------------------------
    */

    'outbound_rate_limit_per_minute' => (int) env('DISCORD_OUTBOUND_RATE_LIMIT_PER_MINUTE', 30),

    /*
    |--------------------------------------------------------------------------
    | Observability (optional; no hard OTEL dependency)
    |--------------------------------------------------------------------------
    |
    | structured_logging — JSON-friendly log context for role sync and outbound posts.
    | metrics_enabled — emit discord.metric log lines hosts can scrape or bridge to OTEL.
    |
    */

    'observability' => [
        'structured_logging' => (bool) env('DISCORD_STRUCTURED_LOGGING', true),
        'metrics_enabled' => (bool) env('DISCORD_METRICS_ENABLED', false),
        'otel_exporter_otlp_endpoint' => env('DISCORD_OTEL_EXPORTER_OTLP_ENDPOINT'),
        'otel_service_name' => env('DISCORD_OTEL_SERVICE_NAME', 'metaforge-discord'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Models (override in host app if needed)
    |--------------------------------------------------------------------------
    */

    'user_model' => env('DISCORD_USER_MODEL', 'App\\Models\\User'),

    'social_account_model' => env('DISCORD_SOCIAL_ACCOUNT_MODEL', 'App\\Models\\SocialAccount'),

];
