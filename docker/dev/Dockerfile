# The Cron Manager dev image (factory#292, step 1): everything a check needs,
# installed once by GitHub Actions, so a cloud session or a CI job pulls it
# instead of fetching packages. Claude sessions can't fetch GitHub-hosted
# Composer packages at all (12-11), so vendor/ is baked in here.
#
# Built by .github/workflows/dev-image.yml for the three SPEC setups (§ CI
# matrix): PHP_VERSION and WP_VERSION, where WP_VERSION is x.y, "latest" or
# "trunk". Published as ghcr.io/performant-web/cm-dev.
#
# What's where:
#   /usr/src/wordpress      WordPress WP_VERSION (the official image copies it
#                           to /var/www/html on first start)
#   /opt/perfcron/vendor    composer install from composer.lock (dev tools:
#                           PHPCS + WPCS, PHPStan, PHPUnit, polyfills)
#   /opt/perfcron/node_modules  npm devDependencies except @wordpress/env
#   /opt/wp-tests-lib       the WordPress PHPUnit suite for the same version
#                           (WP_TESTS_DIR)
#   /ms-playwright          Playwright Chromium and WebKit (BROWSERS; none in
#                           the PHP 8.0 image, see below)
#   /opt/perfcron/wp-version  the exact WordPress version inside
#   wp-content/plugins/action-scheduler  Action Scheduler ACTION_SCHEDULER_VERSION
#                           (inactive; bin/dev activates it), as CI installs it
#   wp-content/plugins/query-monitor  Query Monitor, latest stable (dev stack
#                           only; bin/dev activates it, CI's checks don't)
#   wp-content/plugins/plugin-check  Plugin Check, latest stable, as CI's
#                           plugin-check-action installs it (inactive;
#                           bin/check --full runs it on the distributable)
#   /opt/wp-cli-packages    wp profile and wp doctor (WP_CLI_PACKAGES_DIR)
#   pdftotext, pdffonts     poppler-utils, for the plugins that share this image
#                           and make PDFs (performant-pdf-invoices checks a
#                           PDF's reading order and fonts with them)
ARG PHP_VERSION=8.3

FROM composer:2 AS composer
FROM node:22-bookworm-slim AS node

FROM wordpress:php${PHP_VERSION}-apache
ARG WP_VERSION=latest
# Action Scheduler, as ci.yml's companions: 4.1.0 with WordPress 6.8, else 4.2.0.
# Baked in because Claude sessions can't reach downloads.wordpress.org.
ARG ACTION_SCHEDULER_VERSION=4.2.0
# Playwright browsers to install, or empty for none. The PHP 8.0 base image
# is Debian 11, for which Playwright 1.65 ships no browsers; Playwright talks
# to WordPress over HTTP, so the most-common image's browsers test that stack.
ARG BROWSERS="chromium webkit"

LABEL org.opencontainers.image.source="https://github.com/Performant-Web/performant-cron-manager" \
	org.opencontainers.image.description="Performant Cron Manager dev image: WordPress, WP-CLI, Composer vendor/, the WordPress test suite, Node tools and Playwright" \
	org.opencontainers.image.licenses="GPL-2.0-or-later"

ENV PERFCRON_TOOLS=/opt/perfcron \
	WP_TESTS_DIR=/opt/wp-tests-lib \
	PLAYWRIGHT_BROWSERS_PATH=/ms-playwright \
	COMPOSER_HOME=/tmp/composer \
	COMPOSER_NO_INTERACTION=1 \
	NPM_CONFIG_UPDATE_NOTIFIER=false \
	PATH=/opt/perfcron/vendor/bin:/opt/perfcron/node_modules/.bin:$PATH

# Tools the steps below and the checks use. The PHP 8.0 base image was last
# built in 2023 on Debian 11, whose packages now come from archive.debian.org
# (deb.debian.org's security pool no longer has them: 404s, 12-11).
RUN set -eux; \
	if grep -q '^VERSION_CODENAME=bullseye' /etc/os-release; then \
		rm -f /etc/apt/sources.list.d/*; \
		printf '%s\n' \
			'deb http://archive.debian.org/debian bullseye main' \
			'deb http://archive.debian.org/debian bullseye-updates main' \
			'deb http://archive.debian.org/debian-security bullseye-security main' \
			> /etc/apt/sources.list; \
	fi; \
	apt-get update; \
	apt-get install -y --no-install-recommends git unzip subversion less mariadb-client poppler-utils; \
	rm -rf /var/lib/apt/lists/*

# WP-CLI and Composer, and two WP-CLI packages for looking inside a running
# site (factory#292): `wp profile` (where a request's time goes) and
# `wp doctor` (common problems, autoload size, cron health).
ENV WP_CLI_PACKAGES_DIR=/opt/wp-cli-packages
RUN set -eux; \
	curl -fsSLo /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar; \
	chmod +x /usr/local/bin/wp; \
	wp --allow-root --version; \
	for pkg in wp-cli/profile-command:@stable wp-cli/doctor-command:@stable; do \
		WP_CLI_PHP_ARGS='-d memory_limit=1G' wp --allow-root package install "$pkg"; \
	done; \
	rm -rf /root/.wp-cli/cache "$COMPOSER_HOME/cache"; \
	chmod -R a+rX "$WP_CLI_PACKAGES_DIR"; \
	wp --allow-root package list --fields=name,version
COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# WordPress WP_VERSION in place of the version the base image ships. The
# image's own wp-config-docker.php and .htaccess are kept.
RUN set -eux; \
	case "$WP_VERSION" in \
		latest) url=https://wordpress.org/latest.tar.gz ;; \
		trunk) url=https://wordpress.org/nightly-builds/wordpress-latest.zip ;; \
		*) url="https://wordpress.org/wordpress-${WP_VERSION}.tar.gz" ;; \
	esac; \
	mkdir -p /tmp/keep; \
	cp -a /usr/src/wordpress/wp-config-docker.php /tmp/keep/; \
	[ ! -f /usr/src/wordpress/.htaccess ] || cp -a /usr/src/wordpress/.htaccess /tmp/keep/; \
	rm -rf /usr/src/wordpress; \
	cd /usr/src; \
	case "$url" in \
		*.zip) curl -fsSLo wp.zip "$url"; unzip -q wp.zip; rm wp.zip ;; \
		*) curl -fsSL "$url" | tar -xz ;; \
	esac; \
	cp -a /tmp/keep/. /usr/src/wordpress/; \
	rm -rf /tmp/keep; \
	mkdir -p /usr/src/wordpress/wp-content/uploads; \
	curl -fsSLo /tmp/as.zip "https://downloads.wordpress.org/plugin/action-scheduler.${ACTION_SCHEDULER_VERSION}.zip"; \
	unzip -q /tmp/as.zip -d /usr/src/wordpress/wp-content/plugins; \
	rm /tmp/as.zip; \
	curl -fsSLo /tmp/qm.zip https://downloads.wordpress.org/plugin/query-monitor.latest-stable.zip; \
	unzip -q /tmp/qm.zip -d /usr/src/wordpress/wp-content/plugins; \
	rm /tmp/qm.zip; \
	curl -fsSLo /tmp/pc.zip https://downloads.wordpress.org/plugin/plugin-check.latest-stable.zip; \
	unzip -q /tmp/pc.zip -d /usr/src/wordpress/wp-content/plugins; \
	rm /tmp/pc.zip; \
	chown -R www-data:www-data /usr/src/wordpress; \
	mkdir -p /opt/perfcron; \
	php -r 'include "/usr/src/wordpress/wp-includes/version.php"; echo $wp_version, "\n";' > /opt/perfcron/wp-version; \
	cat /opt/perfcron/wp-version

# The WordPress PHPUnit suite for the same version: the release's tag on
# develop.svn.wordpress.org, or trunk.
RUN set -eux; \
	version="$(cat /opt/perfcron/wp-version)"; \
	case "$WP_VERSION" in trunk) path=trunk ;; *) path="tags/${version}" ;; esac; \
	base="https://develop.svn.wordpress.org/${path}"; \
	mkdir -p "$WP_TESTS_DIR"; \
	svn export -q "${base}/tests/phpunit/includes/" "$WP_TESTS_DIR/includes"; \
	svn export -q "${base}/tests/phpunit/data/" "$WP_TESTS_DIR/data"; \
	svn export -q "${base}/wp-tests-config-sample.php" "$WP_TESTS_DIR/wp-tests-config-sample.php"; \
	test -f "$WP_TESTS_DIR/includes/bootstrap.php"

# Composer dev tools from the lock file. Only the manifests are copied, so
# this layer changes only when they do. A checkout uses it with
# `composer dump-autoload` (offline) after linking or copying vendor/.
COPY composer.json composer.lock /opt/perfcron/
RUN set -eux; \
	cd /opt/perfcron; \
	composer install --no-progress --prefer-dist --no-scripts; \
	rm -rf "$COMPOSER_HOME/cache"; \
	vendor/bin/phpunit --version; \
	vendor/bin/phpcs -i

# Node, and the npm devDependencies from the lock file except @wordpress/env
# (the dev image replaces it). --ignore-scripts: nothing runs at install;
# Playwright's browsers are installed explicitly below.
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN set -eux; \
	ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm; \
	ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx; \
	node --version; npm --version
COPY package.json package-lock.json /opt/perfcron/
RUN set -eux; \
	cd /opt/perfcron; \
	npm pkg delete 'devDependencies.@wordpress/env'; \
	npm install --no-audit --no-fund --ignore-scripts; \
	npm cache clean --force; \
	test ! -e node_modules/@wordpress/env

# Playwright Chromium and WebKit with their system libraries, at the version
# the lock file pins.
RUN set -eux; \
	cd /opt/perfcron; \
	npx playwright --version; \
	if [ -n "$BROWSERS" ]; then \
		npx playwright install --with-deps $BROWSERS; \
		rm -rf /var/lib/apt/lists/*; \
	fi
