# ==============================================================================
# Stage 1: Build Frontend Assets (Vite)
# ==============================================================================
# Images are pinned by tag and digest (US-019); Dependabot (docker) proposes updates.
FROM node:24.18.0-alpine@sha256:a0b9bf06e4e6193cf7a0f58816cc935ff8c2a908f81e6f1a95432d679c54fbfd AS frontend-builder

WORKDIR /app

# Dependencies first, so a source change keeps the npm layer cached
COPY package.json package-lock.json ./
RUN npm ci

# The whole tree, as on the recette: the build imports config/studio, runs
# scripts/prune-stale-assets.mjs and Tailwind scans the templates and the
# PHP sources for class names (.dockerignore keeps the rest out).
COPY . .
RUN npm run build

# ==============================================================================
# Stage 2: Production PHP Application with Nginx & Supervisor
# ==============================================================================
FROM php:8.2.34-fpm-bookworm@sha256:76ba16ca0fa4b202b57299d3bd96672c0ddc98fa81dc95fd495696723b52584a

# Runtime system packages only: no git, no build headers (US-051). unzip is
# kept for Composer archive extraction; curl serves the HEALTHCHECK.
# The base image is pinned by digest, so its Debian packages age between two
# digest bumps: apply the Debian security updates at build time, otherwise
# the Trivy image gate fails on every CVE fixed since the pinned digest.
RUN apt-get update && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends \
    nginx \
    supervisor \
    unzip \
    curl \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions helper
COPY --from=mlocati/php-extension-installer:2.12.0@sha256:1afade3e29cfc97362cf5885e5ac333bf2faab1146cb28ebbb59b17e68f87e88 /usr/bin/install-php-extensions /usr/local/bin/

# Install required PHP extensions
RUN install-php-extensions \
    pdo_mysql \
    pdo_sqlite \
    gd \
    intl \
    bcmath \
    zip \
    opcache \
    sodium \
    mbstring \
    sockets \
    exif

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

# Copy application source code
COPY . .

# Copy built frontend assets from frontend-builder stage
COPY --from=frontend-builder /app/public /var/www/html/public

# Install PHP dependencies without dev packages
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Copy configurations
COPY docker/nginx-main.conf /etc/nginx/nginx.conf
COPY docker/nginx.conf /etc/nginx/sites-available/default
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/custom.ini
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY docker/cron-runner.sh /usr/local/bin/cron-runner.sh

# Set executable permissions
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/cron-runner.sh

# php-fpm's master runs as www-data (US-051): the pool's user/group switch only
# applies to a root master and would otherwise log a warning at every start.
RUN sed -i -E 's/^(user|group) = www-data$/;\1 = www-data/' /usr/local/etc/php-fpm.d/www.conf

# Ensure storage directories exist with correct permissions, and give the
# unprivileged web user its Nginx working directories.
RUN mkdir -p var/cache var/log var/private/uploads var/private/embeddings public/uploads \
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
LABEL org.opencontainers.image.revision="${BUILD_SHA}"

# Expose the unprivileged HTTP port (nginx runs as www-data)
EXPOSE 8080

# Configure health check for Coolify
# Liveness probe (US-061): the process answers. Load balancers must use
# /health/ready instead, which also checks the database, storage and secrets.
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -fsS http://localhost:8080/health/live || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
