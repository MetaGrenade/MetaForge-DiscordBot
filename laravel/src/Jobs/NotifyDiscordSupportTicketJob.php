<?php

namespace MetaForge\Discord\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use MetaForge\Discord\Jobs\Concerns\RetriesDiscordWork;
use MetaForge\Discord\Jobs\Middleware\HandleDiscordApiErrors;
use MetaForge\Discord\Services\SupportTicketMirrorService;
use MetaForge\Discord\Support\SupportTicketMirrorPayload;

class NotifyDiscordSupportTicketJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesDiscordWork, SerializesModels;

    public function __construct(
        public SupportTicketMirrorPayload $payload,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('ticket:'.$this->payload->ticketId))->releaseAfter(10)->expireAfter(120),
            new HandleDiscordApiErrors,
        ];
    }

    public function handle(SupportTicketMirrorService $mirror): void
    {
        $mirror->mirror($this->payload);
    }
}
