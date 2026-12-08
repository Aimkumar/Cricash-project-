FROM php:8.2-apache

# MySQL / MariaDB extensions install karein
RUN docker-php-ext-install mysqli pdo pdo_mysql

# Apache mod_rewrite enable karein
RUN a2enmod rewrite

# Project files ko Apache web root mein copy karein
COPY . /var/www/html/

# Web server user ko files ke permissions dein
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80
