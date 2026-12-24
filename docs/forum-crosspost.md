# Forum and announcement cross-post

Cross-post **new forum threads** (or RSS feed items) from MetaForge to a Discord channel. Outbound posts are **queued** and rate-limited (`discord-outbound`).

> **MetaForger today:** `App\Events\ForumPostCreated` is raised for **replies** only, so the event cannot announce a new thread. Use the [feed](#rss--atom-poll-optional) until the app raises an event for new threads.

## Event-driven

For apps that raise an event when a thread is published. Enable cross-post in `.env`:

```env
DISCORD_FORUM_CROSSPOST_ENABLED=true
DISCORD_FORUM_CROSSPOST_CHANNEL_ID=123456789012345678
# or webhook-only:
# DISCORD_FORUM_CROSSPOST_WEBHOOK_URL=https://discord.com/api/webhooks/...

DISCORD_FORUM_CROSSPOST_EVENT_CLASSES=App\\Events\\ForumPostCreated
DISCORD_FORUM_CROSSPOST_MODE=new_threads
# Optional board filter (comma slugs):
# DISCORD_FORUM_CROSSPOST_BOARD_SLUGS=announcements,news
```

When `DISCORD_FORUM_CROSSPOST_MODE=new_threads`, only the **first post** on a thread is mirrored (replies are skipped).

If your host app does not expose canonical thread URLs on the event, set:

```env
DISCORD_FORUM_CROSSPOST_URL_TEMPLATE="${APP_URL}/forum/{board}/{thread}"
```

## RSS / Atom poll (optional)

For MetaForger, whose feed (Atom) is at `/forum/feed`, or `/forum/{board}/feed` for one board:

```env
DISCORD_FORUM_CROSSPOST_ENABLED=true
DISCORD_FORUM_CROSSPOST_CHANNEL_ID=123456789012345678
DISCORD_FORUM_RSS_URL="${APP_URL}/forum/feed"
```

The package reads it every 15 minutes (`DISCORD_SCHEDULE_FORUM_RSS_SYNC`). By hand:

```bash
php artisan discord:forum-rss-sync --limit=10
```

The first run posts what the feed holds at that moment, up to the limit, oldest first.

Dedupe uses table `discord_forum_crosspost_log` (`source_key` = feed guid/id).

## Bot dependency

Cross-post uses the **Laravel queue + Discord bot token** (`DISCORD_BOT_TOKEN`) when posting to a channel ID. The gateway bot process does not need changes for RSS/event mode.

## Security

- Embeds contain public forum title/excerpt/URL only — no author email.
- Disable with `DISCORD_FORUM_CROSSPOST_ENABLED=false` on staging.

See [security.md](./security.md).
