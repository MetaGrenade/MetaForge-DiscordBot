<?php

namespace MetaForge\Discord\Tests\Feature;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use MetaForge\Discord\Jobs\CrossPostForumItemJob;
use MetaForge\Discord\Listeners\QueueForumDiscordCrosspost;
use MetaForge\Discord\Models\DiscordForumCrosspostLog;
use MetaForge\Discord\Tests\TestCase;

class ForumFeedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('discord.forum_crosspost_enabled', true);
        config()->set('discord.forum_rss_url', 'https://site.test/forum/feed');
        Bus::fake([CrossPostForumItemJob::class]);
    }

    public function test_metaforgers_atom_feed_is_read(): void
    {
        $this->feed(<<<'XML'
            <feed xmlns="http://www.w3.org/2005/Atom">
                <title>Forum</title>
                <link href="https://site.test/forum/feed" rel="self" />
                <entry>
                    <title>Newer &amp; better</title>
                    <id>https://site.test/forum/news/b</id>
                    <link href="https://site.test/forum/news/b" />
                    <category term="news" label="News" />
                    <summary type="text">What it says</summary>
                </entry>
                <entry><title>Older</title><id>https://site.test/forum/news/a</id><link href="https://site.test/forum/news/a" /></entry>
            </feed>
            XML);

        $this->assertSame([
            ['title' => 'Older', 'url' => 'https://site.test/forum/news/a', 'excerpt' => '', 'board_slug' => null],
            ['title' => 'Newer & better', 'url' => 'https://site.test/forum/news/b', 'excerpt' => 'What it says', 'board_slug' => 'news'],
        ], $this->queued());
    }

    public function test_a_feed_with_a_namespace_prefix_is_read(): void
    {
        $this->feed('<a:feed xmlns:a="http://www.w3.org/2005/Atom"><a:entry><a:title>T</a:title><a:id>1</a:id><a:link href="https://site.test/1"/></a:entry></a:feed>');

        $this->assertSame(['T'], array_column($this->queued(), 'title'));
    }

    public function test_what_was_posted_before_does_not_use_up_the_limit(): void
    {
        $items = '';
        foreach ([3, 2, 1] as $id) {
            $items .= "<item><title>T{$id}</title><link>https://site.test/{$id}</link><guid>{$id}</guid></item>";
        }
        DiscordForumCrosspostLog::query()->create(['source_key' => 'forum-rss:'.sha1('3')]);

        $this->feed("<rss version=\"2.0\"><channel>{$items}</channel></rss>", 1);

        $this->assertSame(['T2'], array_column($this->queued(), 'title'));
    }

    public function test_a_reply_is_not_posted_as_a_new_thread(): void
    {
        Route::get('/forum/{board}/{thread}', fn () => '')->name('forum.threads.show');
        app('router')->getRoutes()->refreshNameLookups();

        // As MetaForger's ForumPostCreated: public properties, no methods.
        $thread = new class
        {
            public int $id = 1;

            public string $title = 'Thread';

            public string $slug = 'thread';

            public object $board;

            public int $replies = 1;

            public function posts(): object
            {
                return new class($this->replies)
                {
                    public function __construct(private int $count) {}

                    public function count(): int
                    {
                        return $this->count;
                    }
                };
            }
        };
        $thread->board = (object) ['slug' => 'news'];
        $event = (object) ['thread' => $thread, 'post' => (object) ['id' => 7, 'body' => 'Text']];

        app(QueueForumDiscordCrosspost::class)->handle($event);
        $thread->replies = 2;
        app(QueueForumDiscordCrosspost::class)->handle($event);

        $this->assertSame(['http://localhost/forum/news/thread'], array_column($this->queued(), 'url'));
    }

    private function feed(string $xml, int $limit = 10): void
    {
        Http::fake(['https://site.test/*' => Http::response('<?xml version="1.0" encoding="UTF-8"?>'.$xml)]);

        $this->artisan('discord:forum-rss-sync', ['--limit' => $limit])->assertSuccessful();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queued(): array
    {
        return Bus::dispatched(CrossPostForumItemJob::class)->pluck('item')->all();
    }
}
