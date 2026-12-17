PHP_VERSION ?= 8.1

DOCKER_RUN = docker run --rm -v "$(CURDIR)":/app -w /app -u "$$(id -u):$$(id -g)" -e COMPOSER_HOME=/tmp/composer

PHP      ?= $(DOCKER_RUN) php:$(PHP_VERSION)-cli php
COMPOSER ?= $(DOCKER_RUN) composer:2 composer

.DEFAULT_GOAL := check

.PHONY: check install audit phpstan phpcs phpunit

check: audit phpstan phpcs phpunit

install: vendor

audit:
	$(COMPOSER) audit --locked --no-interaction

vendor: composer.json composer.lock
	$(COMPOSER) install --prefer-dist --no-progress --no-interaction
	@touch vendor

phpstan: vendor
	$(PHP) vendor/bin/phpstan analyse --configuration=phpstan.neon --no-progress --memory-limit=-1

phpcs: vendor
	$(PHP) vendor/bin/phpcs --standard=phpcs.xml.dist

phpunit: vendor
	$(PHP) vendor/bin/phpunit --configuration=phpunit.xml
