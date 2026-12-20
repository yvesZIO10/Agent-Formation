# Dedicated 1-to-N Shared GPT-Live Webinar Audio Relay & Floor Control service.
# Maintains ONE single OpenAI GPT-Live WebRTC session per active webinar room using
# Chromium's production libwebrtc stack, fans out live 24kHz PCM audio + synchronized
# stage commands + live transcript to N attendees over WebSocket, and enforces
# priority Raise-Hand microphone floor control with real-time anti-abuse guardrails.
FROM node:22-bookworm-slim

RUN apt-get update && apt-get install -y --no-install-recommends \
        chromium \
        ca-certificates \
        dumb-init \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --system --home /app --create-home relay

WORKDIR /app
# The exact versions of the lockfile, every build alike.
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund

COPY guardrails.mjs presentation.mjs host-bridge.html server.mjs ./
RUN chown -R relay:relay /app

ENV NODE_ENV=production \
    PORT=3200 \
    CHROMIUM_PATH=/usr/bin/chromium \
    PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1

USER relay
EXPOSE 3200

ENTRYPOINT ["/usr/bin/dumb-init", "--"]
CMD ["node", "server.mjs"]
