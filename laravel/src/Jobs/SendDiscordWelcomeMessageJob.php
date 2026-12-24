<?php

namespace MetaForge\Discord\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use MetaForge\Discord\Jobs\Concerns\RetriesDiscordWork;
use MetaForge\Discord\Jobs\Middleware\HandleDiscordApiErrors;
use MetaForge\Discord\Services\WelcomeMessageService;

class SendDiscordWelcomeMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesDiscordWork, SerializesModels;

    public function __construct(
        public string $discordUserId,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HandleDiscordApiErrors];
    }

    public function handle(WelcomeMessageService $welcome): void
    {
        $welcome->sendForMember($this->discordUserId);
    }
}
