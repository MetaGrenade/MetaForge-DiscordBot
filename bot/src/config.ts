export type MetaForgeTarget = { baseUrl: string; secret: string };

export type BotConfig = {
  token: string;
  guildId: string | null;
  applicationId: string | null;
  metaforge: MetaForgeTarget | null;
  healthFile: string | null;
  warnings: string[];
};

const SNOWFLAKE = /^\d{1,20}$/;
const LOCAL_HOSTS = /^(localhost|127\.\d+\.\d+\.\d+|\[::1\]|host\.docker\.internal|[^.]+|.+\.(test|local|localhost|internal))$/;

/**
 * Reads the settings, and throws on one that cannot work. What works but is probably not meant is in `warnings`.
 */
export function loadConfig(env: NodeJS.ProcessEnv): BotConfig {
  const read = (name: string): string | null => env[name]?.trim() || null;
  const warnings: string[] = [];

  const token = read('DISCORD_BOT_TOKEN');
  if (!token) {
    throw new Error('DISCORD_BOT_TOKEN is required');
  }

  const snowflake = (name: string): string | null => {
    const value = read(name);
    if (value !== null && !SNOWFLAKE.test(value)) {
      throw new Error(`${name} must be a numeric Discord id`);
    }
    return value;
  };

  const guildId = snowflake('DISCORD_GUILD_ID');
  const applicationId = snowflake('DISCORD_APPLICATION_ID');
  if (!guildId) {
    warnings.push('DISCORD_GUILD_ID is not set: member events of every server this bot is in are sent to MetaForger.');
  }

  const url = read('METAFORGE_WEBHOOK_URL');
  const secret = read('METAFORGE_WEBHOOK_SECRET');
  let metaforge: MetaForgeTarget | null = null;

  if (url && secret) {
    metaforge = { baseUrl: checkUrl(url, warnings), secret };

    if (secret.length < 32) {
      warnings.push('METAFORGE_WEBHOOK_SECRET is short: use at least 32 random characters.');
    }
  } else if (url || secret) {
    throw new Error('METAFORGE_WEBHOOK_URL and METAFORGE_WEBHOOK_SECRET must be set together');
  } else {
    warnings.push('METAFORGE_WEBHOOK_URL and METAFORGE_WEBHOOK_SECRET are not set: nothing is sent to MetaForger.');
  }

  return { token, guildId, applicationId, metaforge, healthFile: read('BOT_HEALTH_FILE'), warnings };
}

function checkUrl(value: string, warnings: string[]): string {
  let url: URL;
  try {
    url = new URL(value);
  } catch {
    throw new Error('METAFORGE_WEBHOOK_URL must be a full URL, such as https://metaforger.example.com');
  }

  if (url.protocol !== 'https:' && url.protocol !== 'http:') {
    throw new Error('METAFORGE_WEBHOOK_URL must start with https:// or http://');
  }
  if (url.protocol === 'http:' && !LOCAL_HOSTS.test(url.hostname)) {
    warnings.push('METAFORGE_WEBHOOK_URL is not https: requests are signed, but anyone on the way can read them.');
  }
  if (/\/discord(\/|$)/.test(url.pathname)) {
    warnings.push('METAFORGE_WEBHOOK_URL should be the address of the site alone, without /discord/...');
  }

  return `${url.origin}${url.pathname}`.replace(/\/+$/, '');
}
