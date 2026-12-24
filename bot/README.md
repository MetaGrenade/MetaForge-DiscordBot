# MetaForger Discord gateway bot

Long-lived [discord.js](https://discord.js.org/) v14 process: guild slash commands (`/ping`, `/link`, `/roles`, staff `/ticket`), forwards members who join, leave or change **roles** to MetaForger via signed HTTP.

Laravel role sync and notifications run in **MetaForger** (package `metagrenade/metaforge-discord`), not in this folder.

## Requirements

- Node.js **20+**
- Discord **bot token**, **application ID**, and target **guild ID**
- MetaForger app URL and **shared secret** (same as `DISCORD_BOT_SHARED_SECRET`)

End-to-end checklist (Discord Portal, MetaForger `.env`, migrations, ACP): see [docs/discord-companion-setup.md](../docs/discord-companion-setup.md), or root [README](../README.md#production-setup). Production ops (DLQ retry, metrics): [docs/operations.md](../docs/operations.md).

## Configure

```bash
cp .env.example .env
```

| Variable | Description |
|----------|-------------|
| `DISCORD_BOT_TOKEN` | Bot token from Developer Portal → Bot |
| `DISCORD_GUILD_ID` | Target server snowflake |
| `DISCORD_APPLICATION_ID` | Application ID (slash command registration) |
| `METAFORGE_WEBHOOK_URL` | MetaForger **origin** only, e.g. `https://metaforger.example.com` |
| `METAFORGE_WEBHOOK_SECRET` | Same value as MetaForger `DISCORD_BOT_SHARED_SECRET`, at least 32 random characters |
| `BOT_HEALTH_FILE` | Optional. A file to touch every 30 seconds while connected to Discord (set in the Docker image) |

The address must be the final one: the bot does not follow redirects, which would lose or leak the signed body.

Validate:

```bash
../scripts/setup-check.sh bot
# or from repo root: make setup-check-bot
```

## Run locally

```bash
npm ci
npm run dev
```

Production:

```bash
npm run build
npm start
```

Checks: `npm run typecheck` and `npm test`.

## Docker (from repo root)

```bash
cp bot/.env.example bot/.env
# edit bot/.env
docker compose up --build -d
docker compose logs -f bot
```

## Discord Portal reminders

- Enable **Server Members Intent** on the bot.
- Invite URL scopes: `bot` + `applications.commands`; permission **Manage Roles** for sync.
- Bot role must be **above** roles it assigns.

After deploy or command changes, **restart** this process so guild slash commands re-register.

## Endpoints used on MetaForger

| Method | Path |
|--------|------|
| POST | `/discord/bot/events` |
| POST | `/discord/bot/members/link-status` |
| POST | `/discord/bot/members/roles` |
| POST | `/discord/bot/support-tickets/summary` |

### Bot → Laravel event types

| `type` | Source |
|--------|--------|
| `bot.ready` | Client ready |
| `bot.heartbeat` | Every four minutes while connected |
| `guild.member.add` | Member joined guild |
| `guild.member.update` | Member roles changed: `roles`, and `previous_roles` if the bot had seen the member before |
| `guild.member.remove` | Member left or was removed: `previous_roles` as above |
| `support.ticket.thread_created` | Reserved for future thread mirroring (logged only) |

Events carry an `event_id`, the same on every attempt, and `occurred_at` in milliseconds. While MetaForger cannot be reached they wait in memory and are tried again for 45 minutes; see [docs/operations.md](../docs/operations.md#the-gateway-bot).

All requests use HMAC headers documented in the Laravel package middleware and [docs/security.md](../docs/security.md).
