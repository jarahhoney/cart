FROM php:8.3-cli-alpine

# Composer needs unzip to install packages from dist archives.
RUN apk add --no-cache unzip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Dependencies first, so this layer is rebuilt only when they change.
# Dev dependencies are included: the image also runs the test suite.
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --no-autoloader

COPY . .
RUN composer dump-autoload --optimize

EXPOSE 8080

# PHP's built-in server is enough for a demo; production would use php-fpm behind nginx.
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public", "public/index.php"]
