# ==============================================================================
# Stage 1: Build Frontend Assets (Vite)
# ==============================================================================
FROM node:24.18.0-alpine@sha256:a0b9bf06e4e6193cf7a0f58816cc935ff8c2a908f81e6f1a95432d679c54fbfd AS frontend-builder

WORKDIR /app

# Dependencies first, so a source change keeps the npm layer cached
COPY package.json package-lock.json ./
RUN npm ci

# Tailwind scans the templates and the PHP sources for class names
# (.dockerignore keeps the rest out).
COPY . .
RUN npm run build

# ==============================================================================
# Stage 1b: Whisper, speech to text on our own server (lot 3: dictation,
# audio and video files; lot 5: subtitles). The voice never leaves the platform.
# A static binary, without OpenMP or CPU-specific code, so it runs on any host.
# ==============================================================================
FROM debian:bookworm-slim AS whisper-builder

RUN apt-get update && apt-get install -y --no-install-recommends \
    build-essential cmake git ca-certificates curl \
    && rm -rf /var/lib/apt/lists/*

RUN git clone --depth 1 --branch v1.7.6 https://github.com/ggml-org/whisper.cpp /src \
    && ARCH_FLAGS="" \
    && if [ "$(uname -m)" = "x86_64" ]; then ARCH_FLAGS="-DGGML_AVX=ON -DGGML_AVX2=ON -DGGML_FMA=ON -DGGML_F16C=ON"; fi \
    && cmake -S /src -B /src/build -DCMAKE_BUILD_TYPE=Release -DBUILD_SHARED_LIBS=OFF \
        -DGGML_NATIVE=OFF -DGGML_OPENMP=OFF $ARCH_FLAGS -DWHISPER_BUILD_TESTS=OFF -DWHISPER_BUILD_EXAMPLES=ON \
    && cmake --build /src/build --config Release -j"$(nproc)" --target whisper-cli \
    && install -m 0755 /src/build/bin/whisper-cli /usr/local/bin/whisper-cli

# Quantized Q5_1 small model (~190 MB): 2-3x faster on CPU with virtually identical French accuracy.
RUN --mount=type=bind,source=docker/whisper,target=/whisper sh /whisper/fetch.sh /opt/whisper \
    && ln -sf /opt/whisper/ggml-small-q5_1.bin /opt/whisper/ggml-small.bin

# ==============================================================================
# Stage 2: PHP runtime shared by the application and the test image
# ==============================================================================
FROM php:8.5.12-fpm-bookworm AS php-base

# Runtime system packages only: no git, no build headers (US-051). unzip is
# kept for Composer archive extraction; curl serves the HEALTHCHECK; pdftotext
# (poppler-utils) reads the PDF of the courses for the assistant (lot 7).
# Debian security updates are applied at build time, as the base image ages
# between two bumps of its tag.
RUN apt-get update && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends \
    nginx \
    supervisor \
    unzip \
    curl \
    poppler-utils \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions helper
COPY --from=mlocati/php-extension-installer:2.12.0@sha256:1afade3e29cfc97362cf5885e5ac333bf2faab1146cb28ebbb59b17e68f87e88 /usr/bin/install-php-extensions /usr/local/bin/

# opcache, sodium and mbstring are part of the official image.
RUN install-php-extensions \
    pdo_mysql \
    gd \
    intl \
    bcmath \
    zip

# The base image keeps its compilation toolchain (PHPIZE_DEPS and what they
# pull: gcc, g++, binutils, C headers, perl...) to build extensions. They are
# built above, so the toolchain leaves the production filesystem (US-051).
# Only installed packages are selected; gcc-*-base stays (runtime dependency
# of libgcc).
RUN toolchain="$(dpkg-query -W -f='${db:Status-Abbrev}${Package}\n' \
        'binutils*' 'cpp*' 'gcc-[0-9]*' 'g++-[0-9]*' 'lib*-dev' libc-dev-bin linux-libc-dev \
        m4 patch pkgconf pkgconf-bin libpkgconf3 perl 'perl-modules-*' 'libperl5*' libdpkg-perl \
        2>/dev/null | sed -n 's/^ii //p' | grep -v -- '-base$' | sort -u)" \
    && apt-get purge -y $PHPIZE_DEPS $toolchain \
    && rm -rf /var/lib/apt/lists/*

# Install Composer
COPY --from=composer:2.10.3@sha256:9715c7f69044da2a212a5fbde29ee7da24e364d426560ae6367b060236f847d7 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY docker/php.ini /usr/local/etc/php/conf.d/custom.ini

# ==============================================================================
# Test image: dev dependencies and the test suite, MySQL as the only database
#   docker compose run --rm test
# ==============================================================================
FROM php-base AS test

COPY . .

RUN composer install --optimize-autoloader --no-interaction \
    && mkdir -p var/cache var/log var/private/uploads var/lock public/uploads

ENV ENVIRONMENT=test
ENTRYPOINT ["sh", "/var/www/html/docker/test-entrypoint.sh"]
CMD ["vendor/bin/phpunit"]

# ==============================================================================
# Stage 3: Production Application with Nginx & Supervisor (default target)
# ==============================================================================
FROM php-base AS app

# Whisper, ffmpeg (which turns any audio or video into the 16 kHz mono WAV Whisper reads),
# and yt-dlp (best-effort public video URL import alongside direct/cloud video links).
# Installed before COPY . . so source code edits keep these heavy layers cached.
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg python3 ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && curl -fL --retry 3 -o /usr/local/bin/yt-dlp \
        https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp \
    && chmod 0755 /usr/local/bin/yt-dlp
COPY --from=whisper-builder /usr/local/bin/whisper-cli /usr/local/bin/whisper-cli
COPY --from=whisper-builder /opt/whisper /opt/whisper

# Copy application source code
COPY . .
RUN rm -rf tests

# Copy built frontend assets from frontend-builder stage
COPY --from=frontend-builder /app/public /var/www/html/public

# Install PHP dependencies without dev packages
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Copy configurations
COPY docker/nginx-main.conf /etc/nginx/nginx.conf
COPY docker/nginx.conf /etc/nginx/sites-available/default
COPY docker/chat-streams.conf /usr/local/etc/php-fpm.d/chat-streams.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY docker/cron-runner.sh /usr/local/bin/cron-runner.sh

# Set executable permissions
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/cron-runner.sh

# php-fpm's master runs as www-data (US-051): the pool's user/group switch only
# applies to a root master and would otherwise log a warning at every start.
RUN sed -i -E 's/^(user|group) = www-data$/;\1 = www-data/' /usr/local/etc/php-fpm.d/www.conf

# A turn of Claude keeps its worker after the response, and an open thread
# holds one for its events (lot 3): 5 workers would leave the agents waiting.
# ponytail: a queue and workers when many creators talk at once.
RUN sed -i -E 's/^pm.max_children = .*/pm.max_children = 64/; s/^pm.start_servers = .*/pm.start_servers = 8/; s/^pm.min_spare_servers = .*/pm.min_spare_servers = 4/; s/^pm.max_spare_servers = .*/pm.max_spare_servers = 16/' /usr/local/etc/php-fpm.d/www.conf

# Ensure storage directories exist with correct permissions, and give the
# unprivileged web user its Nginx working directories.
RUN mkdir -p var/cache var/log var/private/uploads public/uploads \
    /var/lib/nginx /var/log/nginx \
    && chown -R www-data:www-data /var/www/html/var /var/www/html/public/uploads \
    /var/lib/nginx /var/log/nginx

# Identity of the release (US-053): the commit this image was built from.
# Passed at build time, for example:
#   docker compose build --build-arg BUILD_SHA="$(git rev-parse HEAD)"
# The application reports it to administrators (/health/version) and stamps
# it on every security audit event. Declared late: changing it never
# invalidates the dependency layers above.
ARG BUILD_SHA=unknown
ENV BUILD_SHA=${BUILD_SHA}
# Processes that take up the works of the agent no request carries, its helpers among them (supervisord.conf).
ENV AGENT_WORKERS=4
LABEL org.opencontainers.image.revision="${BUILD_SHA}"

# Expose the unprivileged HTTP port (nginx runs as www-data)
EXPOSE 8080

# Liveness probe (US-061): the process answers. Load balancers must use
# /health/ready instead, which also checks the database, storage and secrets.
# The first start migrates an empty database: more than 2 minutes on a small
# server, and what waits for a healthy app (Caddy, the media worker) must not
# give up before. A success ends the start period at once.
HEALTHCHECK --interval=30s --timeout=5s --start-period=300s --retries=3 \
    CMD curl -fsS http://localhost:8080/health/live || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
