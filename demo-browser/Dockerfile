# Dedicated Live Demo Browser runner (Node 22 + Chromium + Playwright Core).
# Runs isolated ephemeral browser contexts per live AI demo session, streams frames
# via CDP screencast (MJPEG) + live cursor/highlight SSE, and executes guarded AI actions.
FROM node:22-bookworm-slim

RUN apt-get update && apt-get install -y --no-install-recommends \
        chromium \
        ffmpeg \
        fonts-inter \
        fonts-dejavu-core \
        fonts-liberation \
        ca-certificates \
        dumb-init \
        xvfb \
        xauth \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --system --home /app --create-home browser

WORKDIR /app
# The exact versions of the lockfile, every build alike.
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund

COPY server.mjs agent-browser.mjs addresses.mjs egress-proxy.mjs cloud-capture.mjs mirror-n2.mjs pii-blur.mjs ./
RUN chown -R browser:browser /app

ENV NODE_ENV=production \
    PORT=3100 \
    CHROMIUM_PATH=/usr/bin/chromium \
    PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1

USER browser
EXPOSE 3100

ENTRYPOINT ["/usr/bin/dumb-init", "--"]
# Xvfb gives the headed Chromium (live sessions, Cloud Capture) a virtual display.
CMD ["xvfb-run", "-a", "--server-args=-screen 0 1280x720x24", "node", "server.mjs"]
