<?php

namespace MetaForge\Discord\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use MetaForge\Discord\Jobs\Concerns\RetriesDiscordWork;
use MetaForge\Discord\Jobs\Middleware\HandleDiscordApiErrors;
use MetaForge\Discord\Services\DiscordOutboundMessenger;

/**
 * Delivers one notification. Encrypted on the queue: it holds a webhook's address, or what is written to one member.
 */
class SendDiscordNotificationJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesDiscordWork;

    /**
     * @param  array<string, mixed>  $message
     */
    public function __construct(
        public array $message,
        public ?string $webhookUrl = null,
        public ?string $discordUserId = null,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HandleDiscordApiErrors];
    }

    public function handle(DiscordOutboundMessenger $messenger): void
    {
        if ($this->discordUserId !== null) {
            $messenger->sendDirectMessage($this->discordUserId, $this->message);
        } elseif ($this->webhookUrl !== null) {
            $messenger->sendWebhook($this->webhookUrl, $this->message);
        }
    }
}
