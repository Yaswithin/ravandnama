ARG PHP_IMAGE=php:8.4-cli
FROM ${PHP_IMAGE}
# Official image: mysqlnd is the default driver. Only pdo_mysql is added. The curl extension is already part of the image.
RUN docker-php-ext-install pdo_mysql
WORKDIR /srv/app
