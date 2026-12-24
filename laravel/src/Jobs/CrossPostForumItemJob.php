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
use MetaForge\Discord\Services\ForumCrosspostService;

class CrossPostForumItemJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesDiscordWork, SerializesModels;

    /**
     * @param  array{title: string, url: string, excerpt?: string|null, board_slug?: string|null}  $item
     */
    public function __construct(
        public array $item,
        public string $sourceKey,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->sourceKey))->releaseAfter(10)->expireAfter(120),
            new HandleDiscordApiErrors,
        ];
    }

    public function handle(ForumCrosspostService $crosspost): void
    {
        $crosspost->crosspost($this->item, $this->sourceKey);
    }
}
