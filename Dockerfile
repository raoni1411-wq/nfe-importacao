FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends libxml2-dev libzip-dev libpng-dev libpq-dev unzip git \
 && docker-php-ext-install soap zip gd pdo_pgsql \
 && rm -rf /var/lib/apt/lists/*

# Certificados A1 antigos usam algoritmos "legacy": habilita o provider legacy do OpenSSL 3.
RUN printf 'openssl_conf = openssl_init\n[openssl_init]\nproviders = provider_sect\n[provider_sect]\ndefault = default_sect\nlegacy = legacy_sect\n[default_sect]\nactivate = 1\n[legacy_sect]\nactivate = 1\n' > /etc/ssl/openssl-nfimp.cnf
ENV OPENSSL_CONF=/etc/ssl/openssl-nfimp.cnf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts
COPY . .
RUN composer dump-autoload --optimize --no-dev \
 && mkdir -p data && chown -R www-data:www-data data \
 && rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.* \
 && a2enmod mpm_prefork rewrite headers \
 && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /var/www/html/public>\n  AllowOverride None\n  RewriteEngine On\n  RewriteCond %%{REQUEST_FILENAME} !-f\n  RewriteRule ^ index.php [L]\n</Directory>\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-enabled/nfimp.conf \
 && printf 'upload_max_filesize=2M\npost_max_size=8M\nexpose_php=Off\ndate.timezone=America/Sao_Paulo\nmax_execution_time=120\n' > /usr/local/etc/php/conf.d/nfimp.ini

# Railway e outros definem PORT
CMD ["bash","-c","sed -i \"s/Listen 80/Listen ${PORT:-80}/\" /etc/apache2/ports.conf && sed -i \"s/:80>/:${PORT:-80}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
