# MetaForge Discord — security model

This document describes trust boundaries, authentication, and operational hardening for the **MetaForge-DiscordBot** companion (Laravel package + gateway bot).

## Trust boundaries

| Actor | Capability | Trust |
|-------|------------|-------|
| Internet | No direct access to bot token or shared secret | Untrusted |
| Discord gateway | Delivers guild/member events to the bot process | Semi-trusted (verify snowflakes + guild ID) |
| Gateway bot | Forwards signed events to MetaForge | Trusted if HMAC + timestamp valid |
| MetaForge app | Spatie RBAC, queues, Discord REST | System of record |
| Operators | ACP, artisan, env secrets | Trusted with least privilege |

## Bot → Laravel (webhooks)

All routes under `/discord/bot/*` use middleware `discord.bot` (`VerifyDiscordBotRequest`):

- **Fail closed** when `DISCORD_BOT_SHARED_SECRET` is empty (HTTP 503).
- Requires `X-Discord-Bot-Timestamp` and `X-Discord-Bot-Signature`.
- Rejects a timestamp outside `DISCORD_WEBHOOK_MAX_SKEW` (default 300s), and answers **409** to a signature it has already seen, so a captured request cannot be sent again. This uses the app's cache: with several app servers it has to be a shared one (Redis, database), as for Laravel's locks.
- Whoever signs requests themselves should put a random `request_id` in each body, as the gateway bot does. Two equal bodies in the same second have the same signature, and the second is refused.
- Signature: `HMAC-SHA256(timestamp + '.' + raw_body, secret)` compared with `hash_equals`.

The bot must never log the shared secret or bot token. Use env vars only.

## Laravel → Discord (REST)

- Bot token in `Authorization: Bot …` via `DiscordApiClient` only (never exposed to browsers).
- A Discord webhook's address is its password. It is left out of exceptions and logs, and the queued job that holds one is encrypted.
- No message pings anyone unless it sets `allowed_mentions` itself.
- Outbound sync runs on queues with **rate limiting** (`discord-api` limiter) and HTTP retries honoring **429 Retry-After** where available.
- `SyncUserDiscordRolesJob` is **unique per user until it starts** and uses **WithoutOverlapping** to dedupe concurrent syncs.

## Admin and user HTTP APIs

Package routes:

- `/discord/admin/*` — role mappings, sync control, guild role picker.
- `/discord/user/*` — notification preferences.

They are closed by default. Set these in `config/discord.php` to open them to the right people:

- `admin_middleware` (default `web`, `auth`, `can:manage-discord`): nobody passes until the app defines the `manage-discord` ability or puts its own ACP check here, as laravel-vue does.
- `user_middleware` (default `web`, `auth`).

Whatever the lists say, a guest gets **401** from both groups.

**Role mappings hand out roles.** With `sync_from_discord`, whoever can give a Discord role gives the site role that it is mapped to. Let only those edit mappings who may assign these roles on the site.

## Role sync and privilege escalation

| Direction | Control |
|-----------|---------|
| App → Discord | Only roles listed in `discord_role_mappings` with `sync_to_discord=true`. |
| Discord → app | Only mappings with `sync_from_discord=true`; gated by `DISCORD_SYNC_FROM_DISCORD_ENABLED`. |
| Conflict | `DISCORD_INBOUND_CONFLICT_POLICY`: `discord_wins` (apply Discord) or `app_wins` (ignore inbound). |

What the site itself changed in Discord is recognised when the bot reports it back, and changes nothing. An inbound event applies only the roles that it says changed, and an older event never undoes a newer one.

Access ends when the link does. Mapped Discord roles are taken away when a user loses the site role, unlinks their Discord account (`DISCORD_REVOKE_ROLES_ON_UNLINK`), or deletes their account. Site roles that came from Discord are taken away when the member leaves the server (`DISCORD_SYNC_FROM_DISCORD_ON_LEAVE`).

The bot's own role has to stand **above** every role that it gives or takes: Discord refuses the rest with 403. Keep it **below** the staff roles that it has no business with. Then a leaked bot token cannot hand those out.

## Members' data

- A notification to one member goes to them as a direct message, never to a shared channel, unless `DISCORD_PERSONAL_NOTIFICATION_DELIVERY=webhook`.
- `/link` gives the bot a member's id and name, not their email address.
- `/ticket` shows a ticket's subject, status and priority, and only to staff: a Discord role in `DISCORD_SUPPORT_STAFF_ROLE_IDS`, or a linked user with a permission in `DISCORD_SUPPORT_STAFF_PERMISSIONS` (default `support.acp.view`). `DISCORD_SUPPORT_STAFF_SPATIE_ROLES` counts only when no permission is set.

## Secrets checklist

- Rotate `DISCORD_BOT_SHARED_SECRET` if leaked; update bot `METAFORGE_WEBHOOK_SECRET` in the same change window.
- Never commit `.env`, tokens, or webhook URLs.
- Restrict queue workers and `.env` to infrastructure roles.

## Related

- [support-tickets.md](./support-tickets.md) — ticket mirroring and `/ticket`
- Package middleware: `laravel/src/Http/Middleware/VerifyDiscordBotRequest.php`
