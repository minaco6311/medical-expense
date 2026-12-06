FROM composer:2 AS composer
FROM node:22-bookworm-slim AS node
FROM php:8.4-fpm-bookworm AS runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev tesseract-ocr tesseract-ocr-jpn fonts-noto-cjk imagemagick \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql zip gd intl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
WORKDIR /app

FROM runtime AS php-dependencies
COPY app/composer.* ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist --no-plugins --no-scripts

FROM node AS frontend
WORKDIR /app
COPY app/package*.json ./
RUN if [ -f package-lock.json ]; then npm ci --ignore-scripts --no-audit --no-fund; else npm install --ignore-scripts --no-audit --no-fund; fi
COPY app/ ./
RUN npm run build

FROM runtime AS app
ADD --chmod=644 --checksum=sha256:36bdf9ac823f5911e624c30d0553e890b8abc7c31a65b3ef14da943658c40b79 https://raw.githubusercontent.com/tesseract-ocr/tessdata_best/e12c65a915945e4c28e237a9b52bc4a8f39a0cec/jpn.traineddata /usr/local/share/tessdata-best/jpn.traineddata
RUN chmod 0755 /usr/local/share/tessdata-best \
    && ln -s /usr/share/tesseract-ocr/5/tessdata/eng.traineddata /usr/local/share/tessdata-best/eng.traineddata \
    && runuser -u www-data -- test -r /usr/local/share/tessdata-best/jpn.traineddata \
    && runuser -u www-data -- test -r /usr/local/share/tessdata-best/eng.traineddata
COPY --chown=root:www-data app/ ./
RUN chmod -R a+rX /app \
    && mkdir -p bootstrap/cache \
    && chown www-data:www-data bootstrap/cache
COPY --from=php-dependencies /app/vendor ./vendor
COPY --from=php-dependencies /app/composer.lock ./composer.lock
COPY --from=frontend /app/public/build ./public/build
COPY --from=frontend /app/package-lock.json ./package-lock.json
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/medical-expense-entrypoint
COPY docker/php.ini /usr/local/etc/php/conf.d/medical-expense.ini
ENTRYPOINT ["medical-expense-entrypoint"]
CMD ["php-fpm", "-F"]

FROM nginx:1.28-alpine AS web
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY app/public/ /app/public/
COPY --from=frontend /app/public/build /app/public/build
RUN chmod -R a+rX /app/public
USER 101:101
ENTRYPOINT ["nginx", "-g", "daemon off;"]
