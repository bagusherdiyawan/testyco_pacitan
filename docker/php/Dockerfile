# Composer/PHP runtime used by scripts/composer, compose and the smoke tests.
# Filament (apps/web) needs ext-intl, which the upstream composer image does not ship.
FROM composer@sha256:b6dcd72ca98fa19d0e5b8476de179859704891fad06dd9e0b96833d4c430a5fc
RUN apk add --no-cache icu-libs icu-data-full \
    && apk add --no-cache --virtual .intl-build icu-dev $PHPIZE_DEPS \
    && docker-php-ext-install intl \
    && apk del .intl-build
