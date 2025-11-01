FROM php:8.1-apache

# Install system dependencies
RUN apt-get update && apt-get install -y \
    git \
    curl \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    zip \
    unzip \
    ffmpeg \
    libavcodec-extra \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions
RUN docker-php-ext-install mbstring exif pcntl bcmath gd

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Enable Apache mod_rewrite and mod_headers
RUN a2enmod rewrite headers

# Set working directory
WORKDIR /var/www/html

# Copy application files
COPY . .

# Create necessary directories and set permissions
RUN mkdir -p /tmp/thumbnail_bot \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html \
    && chmod 777 /tmp/thumbnail_bot

# Create data files with proper permissions
RUN touch user_stats.json error_log.json rate_limits.json bot_start_time.txt \
    && chmod 666 user_stats.json error_log.json rate_limits.json bot_start_time.txt

# Health check endpoint
RUN echo '<?php http_response_code(200); echo "OK"; ?>' > health.php

# Expose port
EXPOSE 80

CMD ["apache2-foreground"]