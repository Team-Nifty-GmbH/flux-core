FROM php:8.5

ARG NODE_VERSION=22

ENV DEBIAN_FRONTEND=noninteractive

# Xdebug's default mode (develop) more than doubles the CPU time of a test suite.
# A coverage job sets XDEBUG_MODE=coverage itself.
ENV XDEBUG_MODE=off

# Hashing a password at the default cost of 12 took almost half of a test. It has to be
# set here: testbench package:test --parallel hands the skeleton's BCRYPT_ROUNDS=12 to
# its workers, and that wins over the value in phpunit.xml.
ENV BCRYPT_ROUNDS=4

RUN apt-get update && apt-get install -y --no-install-recommends \
      git curl zip unzip jq libpng-dev libjpeg-dev libfreetype6-dev \
      libzip-dev libicu-dev libonig-dev libexif-dev libmagickwand-dev libxslt1-dev \
      gnupg ca-certificates libncurses6 ghostscript \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) pdo_mysql gd zip bcmath intl exif pcntl sockets xsl calendar \
    && pecl install imagick redis xdebug && docker-php-ext-enable imagick redis xdebug \
    && curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer --2 \
    && curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key | gpg --dearmor -o /etc/apt/keyrings/nodesource.gpg \
    && echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_$NODE_VERSION.x nodistro main" > /etc/apt/sources.list.d/nodesource.list \
    && curl -fsSL https://cli.github.com/packages/githubcli-archive-keyring.gpg | dd of=/usr/share/keyrings/githubcli-archive-keyring.gpg \
    && echo "deb [arch=$(dpkg --print-architecture) signed-by=/usr/share/keyrings/githubcli-archive-keyring.gpg] https://cli.github.com/packages stable main" > /etc/apt/sources.list.d/github-cli.list \
    && apt-get update && apt-get install -y nodejs gh \
    && PLAYWRIGHT_BROWSERS_PATH=/tmp/pw-browsers npx playwright install --with-deps chromium \
    && apt-get -y autoremove && apt-get clean && rm -rf /var/lib/apt/lists/* /var/tmp/*

# Oracle's MySQL client, not MariaDB's: the MariaDB client rejects the
# ssl-mode and column-statistics options in /etc/my.cnf. Oracle ships no
# Debian package for arm64, but the official mysql image is multi-arch and
# its client only needs libncurses6 on top of what this image has.
COPY --from=mysql:8.0 /usr/bin/mysql /usr/bin/mysqldump /usr/local/bin/

# Composer only uses $HOME/.config/composer when /etc/xdg exists (or an XDG_*
# variable is set), otherwise $HOME/.composer. Many workflows write their
# auth.json to /github/home/.config/composer, and the trixie base no longer
# ships /etc/xdg, so keep it explicitly.
RUN mkdir -p /etc/xdg && git config --global --add safe.directory '*'

# Disable SSL for MySQL client tools (CI MySQL service uses self-signed certs)
RUN printf "[client]\nssl-mode=DISABLED\nget-server-public-key=1\n[mysqldump]\nssl-mode=DISABLED\ncolumn-statistics=0\n" > /etc/my.cnf

# The php base image ships no php.ini, so the CLI default of 128M applies.
# Booting a Flux app takes about 111 MB, a full migrate about 127 MB.
RUN echo "memory_limit=2G" > /usr/local/etc/php/conf.d/zz-memory-limit.ini
