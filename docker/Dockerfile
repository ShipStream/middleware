FROM php:8.4-fpm

# Install common PHP extensions used by ShipStream plugins
RUN apt-get update -y \
  && apt-get install -y --no-install-recommends \
       cron \
       libgmp-dev \
       libicu-dev \
       libpcre3-dev \
       libpng-dev \
       libxml2-dev \
       libyaml-dev \
       libzip-dev \
  && docker-php-ext-install -j"$(nproc)" bcmath gd gmp intl soap zip \
  && pecl install oauth yaml \
  && docker-php-ext-enable oauth yaml \
  && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY php.ini /usr/local/etc/php/conf.d/zz-shipstream.ini

# Add crontab file for cron mode
RUN rm -f /etc/crontab
COPY cron.sh /cron.sh
COPY crontab /etc/middleware-crontab
RUN chmod +x /cron.sh && crontab -u www-data /etc/middleware-crontab

# Allow XDebug to be added at build time
ARG XDEBUG
RUN if test -n "$XDEBUG"; then \
      pecl install xdebug && docker-php-ext-enable xdebug && rm -rf /tmp/* \
    ;fi
ENV XDEBUG_CONFIG="idekey=PHPSTORM client_port=9000 client_host=host.docker.internal"
ENV XDEBUG_MODE=develop,debug
