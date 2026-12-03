.DEFAULT_GOAL := run

PORT ?= 8000
# Ergebnisse aus dem S3-Bucket des Analysers; leer = Standardwert aus src/Config.php
# (Bucket thorny-data, Prefix results; Endpunkt und Region aus dem Profil in ~/.aws/config)
S3_BUCKET ?=
S3_PREFIX ?=
S3_PROFILE ?=
S3_ENDPOINT ?=
S3_REGION ?=
# Cache der Dateien aus dem Bucket (1 Tag, jüngster Stichtag 1 Stunde)
CACHE_DIR ?= .cache

VIEWER_ENV := VIEWER_S3_BUCKET="$(S3_BUCKET)" VIEWER_S3_PREFIX="$(S3_PREFIX)" \
	VIEWER_S3_PROFILE="$(S3_PROFILE)" VIEWER_S3_ENDPOINT="$(S3_ENDPOINT)" VIEWER_S3_REGION="$(S3_REGION)"
DOCKER_ENV := -e VIEWER_S3_BUCKET="$(S3_BUCKET)" -e VIEWER_S3_PREFIX="$(S3_PREFIX)" \
	-e VIEWER_S3_PROFILE="$(S3_PROFILE)" -e VIEWER_S3_ENDPOINT="$(S3_ENDPOINT)" -e VIEWER_S3_REGION="$(S3_REGION)" \
	-e VIEWER_CACHE_DIR="/app/$(CACHE_DIR)" -v "$(HOME)/.aws":/root/.aws:ro

PHP_IMAGE ?= php:8.4-cli
COMPOSER_IMAGE ?= composer:2
DOCKER_RUN := docker run --rm -v "$(CURDIR)":/app -w /app

# Lokales PHP/Composer verwenden, sonst auf Docker ausweichen
ifneq ($(shell command -v php 2>/dev/null),)
PHP := php
SERVE := $(VIEWER_ENV) VIEWER_CACHE_DIR="$(CURDIR)/$(CACHE_DIR)" php -S localhost:$(PORT) -t public router.php
else
PHP := $(DOCKER_RUN) $(PHP_IMAGE) php
SERVE := $(DOCKER_RUN) -it -p $(PORT):$(PORT) $(DOCKER_ENV) $(PHP_IMAGE) php -S 0.0.0.0:$(PORT) -t public router.php
endif

ifneq ($(shell command -v composer 2>/dev/null),)
COMPOSER := composer
else
COMPOSER := $(DOCKER_RUN) $(COMPOSER_IMAGE)
endif

# Logos aus assets/ im Repo-Root nach public/assets/ kopieren (dieselben Dateien wie README und Docs)
ASSETS := $(patsubst ../assets/%,public/assets/%,$(wildcard ../assets/*.svg))

public/assets/%.svg: ../assets/%.svg
	@mkdir -p public/assets
	cp $< $@

assets: $(ASSETS)

# Neue Abhängigkeiten in composer.json -> composer.lock aktualisieren, danach installieren
composer.lock: composer.json
	$(COMPOSER) update --no-interaction
	touch $@

vendor/autoload.php: composer.lock
	$(COMPOSER) install --no-interaction
	touch $@

install: vendor/autoload.php

run: vendor/autoload.php assets
	@echo "Scanner-Quartett: http://localhost:$(PORT)  (Cache: $(CACHE_DIR))"
	$(SERVE)

# Zwischengespeicherte Dateien aus dem Bucket löschen, z. B. nach einem neuen Analyser-Lauf
clear-cache:
	rm -rf "$(CACHE_DIR)"

lint:
	@find router.php public src templates -name '*.php' -print0 | xargs -0 -n1 $(PHP) -l

clean:
	rm -rf vendor public/assets

.PHONY: install assets run clear-cache lint clean
