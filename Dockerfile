FROM php:8.4.14-cli-alpine3.21 AS builder

ARG PHRASEA_REFNAME
ARG PHRASEA_REFTYPE
ARG PHRASEA_DATETIME
ARG SITE_NAME="Phrasea Documentation"
ARG SITE_URL="https://doc.phrasea.com"
ARG DOCS_BUILD_STRICT="false"
ARG NODE_OPTIONS="--max-old-space-size=6144"

ENV NODE_OPTIONS=${NODE_OPTIONS}

RUN apk add --no-interactive \
        git \
        nodejs \
        npm \
    && npm install -g pnpm@^10.20.0 \
    && adduser -D -u 1000 app

COPY --from=composer:2.5.8 /usr/bin/composer /usr/bin/composer

USER app

COPY --chown=app:app ./docusaurus/phrasea /srv/docusaurus/phrasea

WORKDIR /srv/docusaurus/phrasea

RUN pnpm install

WORKDIR /srv/builder

COPY --chown=app:app ./builder /srv/builder

RUN composer install --no-dev --optimize-autoloader

FROM builder AS build-docs

ARG DOCS_BUILD_STRICT="false"
ARG NODE_OPTIONS="--max-old-space-size=6144"
# Docusaurus renders the pages (SSG) in one worker thread per CPU by default, each loading the
# whole server bundle (every version, every locale) on top of the main process: a release build
# (all the versions) was killed for lack of memory. Pages are rendered in the main process instead.
ARG DOCUSAURUS_SSG_WORKER_THREAD_COUNT="1"
# Duration and memory of each build step, to see which one grows
ARG DOCUSAURUS_PERF_LOGGER="true"

ENV DOCS_BUILD_STRICT=${DOCS_BUILD_STRICT}
ENV NODE_OPTIONS=${NODE_OPTIONS}
ENV DOCUSAURUS_SSG_WORKER_THREAD_COUNT=${DOCUSAURUS_SSG_WORKER_THREAD_COUNT}
ENV DOCUSAURUS_PERF_LOGGER=${DOCUSAURUS_PERF_LOGGER}

COPY --chown=app:app ./downloads /srv/downloads

RUN ["php", "application.php", "-vvv", "build"]

FROM nginx:1.29.3-alpine3.22

ARG PHRASEA_REFTYPE

ENV URL=https://doc.phrasea.com

COPY ./docusaurus/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY ./docusaurus/nginx/headers-${PHRASEA_REFTYPE}.conf /etc/nginx/snippets/headers.conf
COPY --from=build-docs /srv/docusaurus/phrasea/build/ /usr/share/nginx/html/
