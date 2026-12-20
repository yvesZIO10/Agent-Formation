# Le préparateur de vidéos : construit en Rust, tourne avec ffmpeg + OpenScreen natif, ne parle qu'à la plateforme.
FROM rust:1.90-slim-bookworm@sha256:64232e656c058f4468e8d024e990acff04f0fd5a5c0a88a574dc37773d7325c9 AS build
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg && rm -rf /var/lib/apt/lists/*
WORKDIR /src
COPY Cargo.toml Cargo.lock* ./
COPY src ./src
# Les tests passent sur un vrai ffmpeg avant que l'image existe.
RUN cargo test --release --locked
RUN cargo build --release --locked

# Compositeur natif OpenScreen (openscreen-compositor + CLI headless openscreen-render, licence MIT).
FROM rust:1.90-slim-bookworm@sha256:64232e656c058f4468e8d024e990acff04f0fd5a5c0a88a574dc37773d7325c9 AS openscreen-build
SHELL ["/bin/bash", "-euo", "pipefail", "-c"]
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        clang \
        curl \
        libclang-dev \
        pkg-config \
        xz-utils \
    && rm -rf /var/lib/apt/lists/*
RUN FFMPEG_URL="https://github.com/BtbN/FFmpeg-Builds/releases/download/autobuild-2026-07-31-14-10/ffmpeg-n8.1.2-34-g9b6c8969e0-linux64-lgpl-shared-8.1.tar.xz" \
    && FFMPEG_SHA="c882a80f06617149198a98a07a0880a7e881953ae9f9cb931f5be09a4f93caae" \
    && curl -fsSL "$FFMPEG_URL" -o /tmp/ffmpeg.tar.xz \
    && echo "${FFMPEG_SHA}  /tmp/ffmpeg.tar.xz" | sha256sum -c - \
    && mkdir -p /opt/ffmpeg-sdk \
    && tar -xJf /tmp/ffmpeg.tar.xz --strip-components=1 -C /opt/ffmpeg-sdk \
    && rm -f /tmp/ffmpeg.tar.xz
WORKDIR /openscreen
COPY openscreen/Cargo.toml ./
COPY openscreen/compositor ./compositor
COPY openscreen/openscreen-render ./openscreen-render
RUN LIBCLANG_SO="$(ls -1 /usr/lib/llvm-*/lib/libclang.so 2>/dev/null | sort -V | tail -1)" \
    && export LIBCLANG_PATH="$(dirname "$LIBCLANG_SO")" \
    && export FFMPEG_DIR="/opt/ffmpeg-sdk" \
    && export LD_LIBRARY_PATH="/opt/ffmpeg-sdk/lib" \
    && export RUSTFLAGS="-C link-arg=-Wl,-rpath,/opt/openscreen/lib" \
    && cargo test -p openscreen-render --release \
    && cargo build -p openscreen-render --release

FROM node:22-trixie-slim AS hyperframes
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

# Debian Trixie apporte Mesa 25 / LLVM 19 lavapipe (~43 fps CPU pour OpenScreen) + Chromium + FFmpeg.
FROM debian:trixie-slim
RUN apt-get update && apt-get install -y --no-install-recommends \
        ffmpeg \
        ca-certificates \
        chromium \
        fonts-inter \
        fonts-ebgaramond \
        libvulkan1 \
        mesa-vulkan-drivers \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --system --home /work --create-home media \
    && mkdir -p /opt/openscreen/lib /opt/openscreen/assets \
    && printf '#!/bin/sh\nexec /usr/bin/chromium --no-sandbox --use-gl=angle --use-angle=swiftshader --enable-unsafe-swiftshader --disable-extensions --disable-background-networking --host-resolver-rules="EXCLUDE 127.0.0.1, EXCLUDE localhost, MAP * ~NOTFOUND" "$@"\n' > /usr/local/bin/chromium-offline \
    && chmod +x /usr/local/bin/chromium-offline
COPY --from=hyperframes /usr/local/bin/node /usr/local/bin/node
COPY --from=hyperframes /opt/hyperframes /opt/hyperframes
COPY --from=build /src/target/release/media-worker /usr/local/bin/media-worker
COPY --from=openscreen-build /openscreen/target/release/openscreen-render /usr/local/bin/openscreen-render
COPY --from=openscreen-build /opt/ffmpeg-sdk/lib/libavformat.so.62 \
                             /opt/ffmpeg-sdk/lib/libavcodec.so.62 \
                             /opt/ffmpeg-sdk/lib/libavutil.so.60 \
                             /opt/ffmpeg-sdk/lib/libswscale.so.9 \
                             /opt/ffmpeg-sdk/lib/libswresample.so.6 \
                             /opt/ffmpeg-sdk/lib/libavfilter.so.11 \
                             /opt/openscreen/lib/
COPY openscreen/assets /opt/openscreen/assets
COPY openscreen/LICENSE /opt/openscreen/LICENSE
ENV HYPERFRAMES_BROWSER_PATH=/usr/local/bin/chromium-offline \
    CHROME_PATH=/usr/local/bin/chromium-offline \
    PUPPETEER_EXECUTABLE_PATH=/usr/local/bin/chromium-offline \
    HYPERFRAMES_TELEMETRY=0 \
    HYPERFRAMES_BIN=/opt/hyperframes/node_modules/.bin/hyperframes \
    HYPERFRAMES_ASSETS=/opt/hyperframes/vendor \
    OPENSCREEN_RENDER_BIN=/usr/local/bin/openscreen-render \
    OPENSCREEN_ASSETS_DIR=/opt/openscreen/assets \
    OPENSCREEN_FONTS_DIR=/opt/openscreen/assets/fonts \
    XDG_RUNTIME_DIR=/tmp
USER media
WORKDIR /work
ENTRYPOINT ["/usr/local/bin/media-worker"]
