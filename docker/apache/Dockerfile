FROM php:8.4.27-apache

# Apache: URL-Rewrites für Laravel
RUN a2enmod rewrite

# System libs
RUN apt-get update && apt-get install -y --no-install-recommends \
    curl git unzip libzip-dev libicu-dev libonig-dev libxml2-dev libgmp-dev \
  && rm -rf /var/lib/apt/lists/*

# PHP Extensions
RUN docker-php-ext-install -j$(nproc) pdo_mysql mbstring zip intl opcache dom xml xmlwriter gmp

# Fork: optional SQL Server driver for the SIS connector (see docker/app/Dockerfile).
ARG WITH_SQLSRV=false
RUN if [ "$WITH_SQLSRV" = "true" ]; then \
        . /etc/os-release \
        && curl -fsSL -o /tmp/packages-microsoft-prod.deb "https://packages.microsoft.com/config/debian/${VERSION_ID}/packages-microsoft-prod.deb" \
        && dpkg -i /tmp/packages-microsoft-prod.deb \
        && rm /tmp/packages-microsoft-prod.deb \
        && apt-get update \
        && ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18 unixodbc-dev \
        && pecl install pdo_sqlsrv-5.13.3 \
        && docker-php-ext-enable pdo_sqlsrv \
        && rm -rf /var/lib/apt/lists/* /tmp/pear; \
    fi

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Apache vHost für Laravel in /backend/public
COPY docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html/backend

#Start Apache
CMD ["apache2-foreground"]
