FROM golang:1.26.10-bookworm AS go_baseline
FROM golang:1.26.11-bookworm AS go_patched
FROM node:22.18.0-bookworm-slim AS node
FROM composer:2.10.3 AS composer

FROM php:8.4.27-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates git unzip python3 build-essential \
        libonig-dev libpq-dev libssl-dev libxml2-dev pkg-config \
    && docker-php-ext-install -j2 mbstring pdo_pgsql \
    && pecl install mongodb-1.21.0 \
    && docker-php-ext-enable mongodb \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

COPY --from=go_baseline /usr/local/go /opt/go-baseline
COPY --from=go_patched /usr/local/go /opt/go-patched
ENV PATH="/opt/go-baseline/bin:${PATH}" \
    GOTOOLCHAIN=local
RUN GOBIN=/usr/local/bin go install golang.org/x/vuln/cmd/govulncheck@v1.7.0 \
    && go clean -cache -modcache

WORKDIR /workspace
