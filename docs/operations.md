# MetaForger Discord companion — operations

Runbook for production operators after Phase 5 hardening: failed sync recovery, observability, and multi-guild prep.

## Failed sync dead letter

Outbound and inbound role sync jobs record unresolved failures in **`discord_sync_failures`** when:

- A queued job gives up (`failed()` handler), or
- Sync completes with status `failed`.

A user who is not in the Discord server is no failure: they are `skipped`, and get their roles when they join.

There is one open row per member and operation. If it keeps failing, `attempts` goes up; the next sync that works resolves it.

### When a job gives up

| Answer from Discord | What happens |
|---------------------|--------------|
| Rate limit (429, or the app's own limit) | The job waits as long as asked. This never counts as a failure |
| Fault or no answer (5xx, timeout) | Three attempts, further and further apart |
| Refusal (400, 401, 403, 404) | Failed at once: it stays the same until somebody changes a setting. 403 on role sync mostly means that the bot's role is too low |

A job that has waited for six hours is given up.

Each row stores `operation`, optional `user_id` / `discord_user_id`, `guild_id`, JSON `payload` for retry, and `error`.

### Retry

From the MetaForger app root (package installed):

```bash
# Preview
php artisan discord:retry-failures --dry-run

# Re-dispatch up to 50 unresolved failures (default)
php artisan discord:retry-failures

# Custom batch size
php artisan discord:retry-failures --limit=200
```

Rows get `resolved_at` when they are retried. If the job fails again, a new open row is created. An inbound retry asks Discord for the member's roles of that moment; it does not apply the ones that were stored with the failure.

Ensure a **queue worker** is running so retried jobs execute.

### Admin API (ACP / automation)

Authenticated admin JSON routes (same middleware as role mappings):

| Action | Method | Path |
|--------|--------|------|
| Unresolved count (also on sync summary) | `GET` | `/discord/admin/sync/status` → `unresolved_failures` |
| List failures | `GET` | `/discord/admin/sync/failures?per_page=15&unresolved=1` |
| Retry batch | `POST` | `/discord/admin/sync/failures/retry` |

Retry body (optional fields):

```json
{
  "ids": [1, 2],
  "limit": 50,
  "dry_run": false
}
```

Omit `ids` to retry the oldest unresolved rows up to `limit` (default 50). Response: `{ "retried": N, "skipped": M }`.

### Inspect

```sql
SELECT id, operation, user_id, discord_user_id, guild_id, error, last_failed_at
FROM discord_sync_failures
WHERE resolved_at IS NULL
ORDER BY last_failed_at DESC
LIMIT 20;
```

Prefer the admin list endpoint for ACP dashboards; use SQL for ad hoc ops.

Pair with per-user state in `discord_user_sync_states` and bulk runs in `discord_sync_runs`.

## Discord API reachability and timeouts

Outbound calls to Discord (role lists, member updates, webhooks) use bounded HTTP timeouts and translate connection failures into `DiscordApiException` (HTTP **502** on admin JSON routes such as `GET /discord/admin/discord-roles`).

| Env variable | Default | Purpose |
|--------------|---------|---------|
| `DISCORD_API_TIMEOUT` | `10` | Total seconds to wait for a Discord HTTP response |
| `DISCORD_API_CONNECT_TIMEOUT` | `5` | Seconds to wait for TCP/TLS connect |
| `DISCORD_API_RETRY_TIMES` | `5` | Laravel HTTP client retries on HTTP 429 only |
| `DISCORD_API_RETRY_MAX_WAIT` | `5` | Max seconds to sleep per 429; larger `Retry-After` values fail fast with 429 |

Blank or invalid timeout env values fall back to the defaults (never `0`, which would mean “wait forever”).

**What administrators see:** If Discord is down, DNS fails, or the network stalls, role-mapping pages receive **502** JSON with a short `message` (for example `Could not reach Discord: …`) within about `DISCORD_API_TIMEOUT` seconds — not a silent 30s hang and generic **500**. When Discord returns rate limits with a very large `Retry-After`, the package stops immediately instead of holding a PHP worker or queue process for hours.

## Observability

### Structured logging

When `DISCORD_STRUCTURED_LOGGING=true` (default), the package logs events with a `discord_event` key, including:

| Event | Meaning |
|-------|---------|
| `discord.role_sync.outbound.*` | App → Discord role sync |
| `discord.role_sync.inbound.*` | Discord → app role sync |
| `discord.outbound.post` | Bot API or webhook message sent |

Ship these logs to your aggregator (Datadog, CloudWatch, etc.) and filter on `discord_event`.

### Metrics / OpenTelemetry (optional)

No OTEL PHP SDK is required. Set:

```env
DISCORD_METRICS_ENABLED=true
DISCORD_OTEL_EXPORTER_OTLP_ENDPOINT=https://your-collector:4318
DISCORD_OTEL_SERVICE_NAME=metaforge-discord
```

When enabled, counters are emitted as `discord.metric` log lines with `metric`, `delta`, and `attributes`. Bridge them to OTLP in the host app or log pipeline.

## Multi-guild registry

Phase 5 adds **`discord_guilds`** for future multi-server support. Default behavior is unchanged when the table is empty: only `DISCORD_GUILD_ID` is used.

To register guilds explicitly:

```sql
INSERT INTO discord_guilds (guild_id, label, is_primary, enabled, created_at, updated_at)
VALUES ('123456789012345678', 'Main community', true, true, NOW(), NOW());
```

- **Outbound** role sync uses `DISCORD_GUILD_ID`, or the primary enabled row if env is empty.
- **Inbound** events are accepted from `DISCORD_GUILD_ID` and from every **enabled** registry guild. A row for the configured guild with `enabled = false` shuts it out. With neither a setting nor a row, no guild is accepted.
- A guild other than the primary one only adds or takes the roles that an event says changed.
- The gateway bot forwards only its own `DISCORD_GUILD_ID`. Leave that empty in `bot/.env` to forward every server it is in (its slash commands are then not registered).

Set `DISCORD_GUILD_REGISTRY_ENABLED=true` when you rely on registry rows instead of env-only configuration (documentation flag; behavior is driven by table contents).

## Suggested schedules

| Task | Command | Cadence |
|------|---------|---------|
| Stale role sync | `discord:sync-roles --stale` | Hourly (package default when enabled) |
| Forum feed | `discord:forum-rss-sync` | Every 15 minutes (package default when cross-posting is on and a feed is set) |
| Old records | `discord:prune` | Daily (package default) |
| Failure retry | `discord:retry-failures` | Every 15–60 minutes (add to host scheduler) |

Example host `routes/console.php` or scheduler:

```php
$schedule->command('discord:retry-failures --limit=100')->everyFifteenMinutes();
```

The package's own schedules run on one server (`onOneServer`) and can be switched off with `DISCORD_SCHEDULE_STALE_SYNC`, `DISCORD_SCHEDULE_FORUM_RSS_SYNC` and `DISCORD_SCHEDULE_PRUNE`.

`discord:prune` deletes sync runs and resolved failures that are older than `DISCORD_RETENTION_DAYS` (30), and marks a run that has been "running" for more than a day as failed.

## How soon a role change arrives

With `DISCORD_ROLE_SYNC_ON_CHANGE=true` (default) a sync is queued a few seconds after a role is given or taken, an account is linked, or a member joins the server. For this the package turns on Spatie's `permission.events_enabled`. Roles changed by SQL raise no event; the hourly stale sync picks those up within `DISCORD_STALE_SYNC_HOURS`.

A sync of everybody is spread out so that it stays under `DISCORD_API_RATE_LIMIT_PER_MINUTE` (50) for as far as it can.

## The gateway bot

`GET /discord/admin/sync/status` has `bot: { online, last_seen_at }`. The bot reports every four minutes and counts as offline after ten.

Events that MetaForger cannot take are kept in the bot's memory, in order per member, and tried again for 45 minutes. They are lost if the bot is restarted in the meantime (it uses its last seconds to deliver them), and Discord does not repeat what happened while the bot was down. Outbound roles are repaired by the stale sync; a role that was given **in Discord** during such a gap reaches the site only when it is changed again.

In Docker, `docker ps` shows the container as `unhealthy` when it has had no connection to Discord for 90 seconds.

## Upgrading

Update the Laravel side first, run `php artisan migrate` and `php artisan queue:restart`, and then restart the bot. An older bot keeps working with the new package.

## Related docs

- Setup checklist: [discord-companion-setup.md](./discord-companion-setup.md)
- Security: [security.md](./security.md)
