<?php

namespace MetaForge\Discord\Notifications\Channels;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use MetaForge\Discord\Contracts\DiscordNotifiableNotification;
use MetaForge\Discord\Jobs\SendDiscordNotificationJob;
use MetaForge\Discord\Services\DiscordMemberLookupService;
use MetaForge\Discord\Services\DiscordNotificationPreferenceService;

/**
 * Sends a notification to Discord: one that implements DiscordNotifiableNotification as a direct message to the member who opted in, any
 * other to a webhook (the message's own `webhook_url`, or the default one).
 */
class DiscordWebhookChannel
{
    public function __construct(
        private readonly DiscordNotificationPreferenceService $preferences,
        private readonly DiscordMemberLookupService $members,
    ) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! method_exists($notification, 'toDiscord')) {
            return;
        }

        $personal = $notification instanceof DiscordNotifiableNotification && $notifiable instanceof Model;

        if ($personal && ! $this->preferences->isEnabled($notifiable, $notification->discordNotificationCategory())) {
            return;
        }

        /** @var array{content?: string, embeds?: list<array<string, mixed>>, username?: string, webhook_url?: string}|null $message */
        $message = $notification->toDiscord($notifiable);

        if ($message === null) {
            return;
        }

        $webhookUrl = $message['webhook_url'] ?? null;
        unset($message['webhook_url']);

        // What is meant for one member goes to that member. The default webhook is a channel other people read.
        if ($personal && $webhookUrl === null && config('discord.personal_notification_delivery', 'dm') !== 'webhook') {
            $this->sendToMember($notifiable, $message);

            return;
        }

        $webhookUrl ??= config('discord.default_webhook_url');

        if (! is_string($webhookUrl) || $webhookUrl === '') {
            return;
        }

        SendDiscordNotificationJob::dispatch($message, $webhookUrl);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function sendToMember(Model $notifiable, array $message): void
    {
        $discordUserId = $this->members->discordIdForUser($notifiable->getKey());

        if ($discordUserId === null || (string) config('discord.bot_token') === '') {
            return;
        }

        SendDiscordNotificationJob::dispatch($message, null, $discordUserId);
    }
}
