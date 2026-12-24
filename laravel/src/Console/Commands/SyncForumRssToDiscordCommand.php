<?php

namespace MetaForge\Discord\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use MetaForge\Discord\Jobs\CrossPostForumItemJob;
use MetaForge\Discord\Models\DiscordForumCrosspostLog;

class SyncForumRssToDiscordCommand extends Command
{
    private const ATOM = 'http://www.w3.org/2005/Atom';

    protected $signature = 'discord:forum-rss-sync {--limit=10 : Maximum new items to queue per run}';

    protected $description = 'Poll the configured forum RSS/Atom feed and queue Discord cross-posts for new entries.';

    public function handle(): int
    {
        if (! config('discord.forum_crosspost_enabled', false)) {
            $this->warn('Forum cross-post is disabled (DISCORD_FORUM_CROSSPOST_ENABLED=false).');

            return self::SUCCESS;
        }

        $feedUrl = (string) config('discord.forum_rss_url', '');
        if ($feedUrl === '') {
            $this->error('Set DISCORD_FORUM_RSS_URL to your MetaForge forum feed URL.');

            return self::FAILURE;
        }

        try {
            $response = Http::timeout(20)->connectTimeout(5)->get($feedUrl);
        } catch (ConnectionException) {
            $this->error('The feed could not be reached.');

            return self::FAILURE;
        }

        if (! $response->successful()) {
            $this->error('Feed request failed with HTTP '.$response->status());

            return self::FAILURE;
        }

        $xml = @simplexml_load_string($response->body(), \SimpleXMLElement::class, LIBXML_NONET);
        if ($xml === false) {
            $this->error('Could not parse feed XML.');

            return self::FAILURE;
        }

        $items = $this->extractItems($xml);
        $limit = max(1, (int) $this->option('limit'));
        $queued = 0;

        // What was posted before is left out first, so that it does not use up the limit (or, as a job, the rate limit).
        $posted = [];
        foreach (array_chunk(array_column($items, 'source_key'), 500) as $keys) {
            $posted += array_flip(DiscordForumCrosspostLog::query()->whereIn('source_key', $keys)->pluck('source_key')->all());
        }

        $new = array_slice(array_filter($items, fn (array $item) => ! isset($posted[$item['source_key']])), 0, $limit);

        // Feeds have the newest first; a channel reads the other way.
        foreach (array_reverse($new) as $item) {
            CrossPostForumItemJob::dispatch($item['payload'], $item['source_key']);
            $queued++;
        }

        $this->info("Queued {$queued} forum RSS cross-post job(s).");

        return self::SUCCESS;
    }

    /**
     * @return list<array{source_key: string, payload: array{title: string, url: string, excerpt?: string|null, board_slug?: string|null}}>
     */
    private function extractItems(\SimpleXMLElement $xml): array
    {
        $results = [];

        if (isset($xml->channel->item)) {
            foreach ($xml->channel->item as $item) {
                $parsed = $this->parseRssItem($item);
                if ($parsed !== null) {
                    $results[] = $parsed;
                }
            }

            return $results;
        }

        if ($xml->getName() === 'feed') {
            // The elements of a feed that writes its namespace with a prefix (<atom:entry>) are only found through it.
            foreach ($xml->children(self::ATOM)->entry as $entry) {
                $parsed = $this->parseAtomEntry($entry->children(self::ATOM));
                if ($parsed !== null) {
                    $results[] = $parsed;
                }
            }
        }

        return $results;
    }

    /**
     * @return array{source_key: string, payload: array{title: string, url: string, excerpt?: string|null, board_slug?: string|null}}|null
     */
    private function parseRssItem(\SimpleXMLElement $item): ?array
    {
        $title = trim((string) ($item->title ?? ''));
        $url = trim((string) ($item->link ?? ''));
        if ($title === '' || $url === '') {
            return null;
        }

        $guid = trim((string) ($item->guid ?? $url));
        $description = trim(strip_tags((string) ($item->description ?? '')));

        return [
            'source_key' => 'forum-rss:'.sha1($guid),
            'payload' => [
                'title' => $title,
                'url' => $url,
                'excerpt' => mb_substr($description, 0, 280),
                'board_slug' => $this->nullable((string) ($item->category ?? '')),
            ],
        ];
    }

    private function nullable(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @return array{source_key: string, payload: array{title: string, url: string, excerpt?: string|null, board_slug?: string|null}}|null
     */
    private function parseAtomEntry(\SimpleXMLElement $entry): ?array
    {
        $title = trim((string) ($entry->title ?? ''));
        $url = '';

        if (isset($entry->link)) {
            foreach ($entry->link as $link) {
                $attributes = $link->attributes();
                if ($attributes !== null && (string) ($attributes['rel'] ?? 'alternate') === 'alternate') {
                    $url = trim((string) ($attributes['href'] ?? ''));
                    break;
                }
            }
        }

        if ($title === '' || $url === '') {
            return null;
        }

        $id = trim((string) ($entry->id ?? $url));
        $summary = trim(strip_tags((string) ($entry->summary ?? $entry->content ?? '')));

        return [
            'source_key' => 'forum-rss:'.sha1($id),
            'payload' => [
                'title' => $title,
                'url' => $url,
                'excerpt' => mb_substr($summary, 0, 280),
                'board_slug' => isset($entry->category) ? $this->nullable((string) $entry->category->attributes()['term']) : null,
            ],
        ];
    }
}
