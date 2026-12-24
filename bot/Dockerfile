FROM node:22-alpine AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY tsconfig.json ./
COPY src ./src
RUN npm run build && npm prune --omit=dev

FROM node:22-alpine
WORKDIR /app
ENV NODE_ENV=production BOT_HEALTH_FILE=/tmp/metaforge-bot-alive
COPY package.json ./
COPY --from=build /app/node_modules ./node_modules
COPY --from=build /app/dist ./dist
USER node
# The bot touches the file every 30 seconds while it is connected to Discord.
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s \
  CMD ["node", "-e", "process.exit(Date.now() - require('fs').statSync(process.env.BOT_HEALTH_FILE).mtimeMs < 90000 ? 0 : 1)"]
CMD ["node", "dist/index.js"]
