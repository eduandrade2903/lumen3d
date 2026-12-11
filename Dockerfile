FROM php:8.3-apache

ENV TZ=America/Sao_Paulo

# Instala utilitário CLI sqlite3 (útil para inspeção/debug) e valida suporte a pdo_sqlite
RUN apt-get update && apt-get install -y --no-install-recommends \
        sqlite3 \
    && php -m | grep -qi pdo_sqlite \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# Configura DocumentRoot do Apache para /var/www/html/public
# Mantém src/, database/ e schema.sql fora da raiz pública HTTP
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Configuração PHP para desenvolvimento local e fuso horário BR
COPY docker/php.ini /usr/local/etc/php/conf.d/99-lumen.ini

WORKDIR /var/www/html
