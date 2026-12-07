FROM node:22-alpine AS build
WORKDIR /app
COPY package*.json tsconfig.json ./
RUN npm ci
COPY src ./src
RUN npm run build && npm prune --omit=dev

FROM node:22-alpine
WORKDIR /app
ENV NODE_ENV=production
COPY --from=build /app/node_modules ./node_modules
COPY --from=build /app/dist ./dist
COPY package.json ./
USER node
# Re-register the slash commands on every start, so a deploy picks up new ones;
# a failed registration must not keep the bot offline.
CMD ["sh", "-c", "node dist/register.js || echo 'Slash command registration failed'; exec node dist/index.js"]
