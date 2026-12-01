# Le préparateur de vidéos : construit en Rust, tourne avec ffmpeg, ne parle qu'à la plateforme.
FROM rust:1.90-slim-bookworm@sha256:64232e656c058f4468e8d024e990acff04f0fd5a5c0a88a574dc37773d7325c9 AS build
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg && rm -rf /var/lib/apt/lists/*
WORKDIR /src
COPY Cargo.toml Cargo.lock* ./
COPY src ./src
# Les tests passent sur un vrai ffmpeg avant que l'image existe.
RUN cargo test --release --locked
RUN cargo build --release --locked

FROM node:22-bookworm-slim AS hyperframes
WORKDIR /opt/hyperframes
# HyperFrames (Apache 2.0), Anime.js v3 (MIT), Three.js (MIT) et Lucide (ISC) : tout est embarqué dans l'image, jamais chargé depuis Internet.
RUN npm init -y >/dev/null 2>&1 \
    && npm install --omit=dev --no-audit --no-fund hyperframes animejs@3.2.2 lucide three@0.147.0 \
    && mkdir -p /opt/hyperframes/vendor \
    && cp node_modules/animejs/lib/anime.min.js /opt/hyperframes/vendor/anime.min.js \
    && cp node_modules/lucide/dist/umd/lucide.min.js /opt/hyperframes/vendor/lucide.min.js \
    && cp node_modules/three/build/three.min.js /opt/hyperframes/vendor/three.min.js
COPY assets/open-peeps.js /opt/hyperframes/vendor/open-peeps.js
COPY assets/studio-kit.css /opt/hyperframes/vendor/studio-kit.css
COPY assets/motion-physics.js /opt/hyperframes/vendor/motion-physics.js
COPY assets/fonts /opt/hyperframes/vendor/fonts
COPY assets/qa-audit.mjs /opt/hyperframes/qa-audit.mjs
COPY assets/render-audio.mjs /opt/hyperframes/render-audio.mjs
COPY assets/render-cinema.mjs /opt/hyperframes/render-cinema.mjs
COPY assets/mix-audio.mjs /opt/hyperframes/mix-audio.mjs
COPY assets/render-overlay.mjs /opt/hyperframes/render-overlay.mjs
COPY assets/build-sfx.mjs /opt/hyperframes/build-sfx.mjs
RUN node /opt/hyperframes/build-sfx.mjs /opt/hyperframes/sfx

FROM debian:bookworm-20251020-slim@sha256:78d2f66e0fec9e5a39fb2c72ea5e052b548df75602b5215ed01a17171529f706
# Chromium rend le guide mis en scène (PDF, PNG) et les scènes HyperFrames (2D + 3D WebGL SwiftShader) : sans accès réseau externe.
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg ca-certificates chromium fonts-inter fonts-ebgaramond && rm -rf /var/lib/apt/lists/* \
    && useradd --system --home /work --create-home media \
    && printf '#!/bin/sh\nexec /usr/bin/chromium --no-sandbox --use-gl=angle --use-angle=swiftshader --enable-unsafe-swiftshader --disable-extensions --disable-background-networking --host-resolver-rules="EXCLUDE 127.0.0.1, EXCLUDE localhost, MAP * ~NOTFOUND" "$@"\n' > /usr/local/bin/chromium-offline \
    && chmod +x /usr/local/bin/chromium-offline
COPY --from=hyperframes /usr/local/bin/node /usr/local/bin/node
COPY --from=hyperframes /opt/hyperframes /opt/hyperframes
COPY --from=build /src/target/release/media-worker /usr/local/bin/media-worker
ENV HYPERFRAMES_BROWSER_PATH=/usr/local/bin/chromium-offline \
    CHROME_PATH=/usr/local/bin/chromium-offline \
    PUPPETEER_EXECUTABLE_PATH=/usr/local/bin/chromium-offline \
    HYPERFRAMES_TELEMETRY=0 \
    HYPERFRAMES_BIN=/opt/hyperframes/node_modules/.bin/hyperframes \
    HYPERFRAMES_ASSETS=/opt/hyperframes/vendor
USER media
WORKDIR /work
ENTRYPOINT ["/usr/local/bin/media-worker"]
