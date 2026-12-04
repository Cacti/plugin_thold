# Interpreters for the release gate. Nothing here is installed on the machine
# running the gate. Build with --build-arg PHP=<minor> and --target <name>.
ARG PHP=8.2

# What the Pest suite and the linters need: gmp (thold reads 64 bit counters
# with it), mbstring (Pest's own output needs it and the PHP 8.6 image no longer
# carries it), git (the package suite exports the tree) and ps, which the
# notification queue uses to tell a live worker from a reused process id.
FROM php:${PHP}-cli AS unit
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git gettext procps libgmp-dev libonig-dev; \
    docker-php-ext-install gmp mbstring; \
    rm -rf /var/lib/apt/lists/*

# What a live Cacti 1.2.x needs to install, poll and draw graphs.
FROM unit AS live
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        rrdtool snmp mariadb-client \
        libpng-dev libjpeg-dev libfreetype-dev libicu-dev libonig-dev libxml2-dev libsnmp-dev libldap2-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" mysqli pdo_mysql gd intl sockets snmp pcntl ldap; \
    rm -rf /var/lib/apt/lists/*
# Cacti's installer reads the loaded php.ini to check recommended settings, and
# the official image ships none.
RUN set -eux; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    printf 'date.timezone=UTC\nmemory_limit=512M\nmax_execution_time=60\npost_max_size=256M\n' > "$PHP_INI_DIR/conf.d/zz-cacti.ini"
# Containers from this image run as an ordinary user unless the suite asks for
# root (stack.sh does, for the live web container).
USER www-data
