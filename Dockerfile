FROM php:8.3-apache

# MySQL PDO driver, Apache rewrite (api/.htaccess), and .htaccess overrides
RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite \
    && sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf

# Production PHP settings: writable session path, no error display, log to stderr
RUN printf 'session.save_path=/tmp\ndisplay_errors=Off\nlog_errors=On\nerror_log=/dev/stderr\nexpose_php=Off\n' \
    > /usr/local/etc/php/conf.d/zz-portfolio.ini

COPY . /var/www/html/

# Render routes traffic to $PORT (injected at runtime); fall back to 80 for local docker run
ENV PORT=80
EXPOSE 80
CMD ["sh", "-c", "sed -i \"s/Listen 80/Listen ${PORT}/\" /etc/apache2/ports.conf && exec apache2-foreground"]
