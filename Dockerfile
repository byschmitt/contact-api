FROM php:8.4-cli
RUN docker-php-ext-install pdo_mysql
WORKDIR /app
COPY --chown=www-data:www-data public/ public/
COPY --chown=www-data:www-data src/ src/
COPY --chown=www-data:www-data router.php ./
USER www-data
ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 8080
CMD ["php", "-d", "display_errors=0", "-S", "0.0.0.0:8080", "-t", "public", "router.php"]
