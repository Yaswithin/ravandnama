ARG PHP_IMAGE=php:8.4-cli
FROM ${PHP_IMAGE}

# 1) pdo_mysql is not part of the official image and is built here. mysqlnd is the default driver of the official image.
RUN docker-php-ext-install pdo_mysql

# 2) The curl extension is required by lab/lab_common.php and lab/scenario.php (curl_init, curl_multi_init).
#    The official php:*-cli images normally ship it. If another PHP_IMAGE lacks it, it is installed here
#    (Debian/Ubuntu via apt, Alpine via apk). Step 3 fails the build if it is still missing.
RUN set -eu; \
    if ! php -r 'exit(extension_loaded("curl") ? 0 : 1);'; then \
      echo "curl extension missing in base image: installing it"; \
      if command -v apt-get >/dev/null 2>&1; then \
        apt-get update \
        && apt-get install -y --no-install-recommends libcurl4-openssl-dev pkg-config \
        && docker-php-ext-install curl \
        && rm -rf /var/lib/apt/lists/*; \
      elif command -v apk >/dev/null 2>&1; then \
        apk add --no-cache curl-dev $PHPIZE_DEPS \
        && docker-php-ext-install curl; \
      else \
        echo "unsupported base image: cannot install curl" >&2; exit 1; \
      fi; \
    fi

# 3) Build-time verification of everything the lab relies on (see the file for the list).
COPY build_check.php /tmp/build_check.php
RUN php /tmp/build_check.php && rm -f /tmp/build_check.php

WORKDIR /srv/app
