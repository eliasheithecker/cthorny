.DEFAULT_GOAL := run

PORT ?= 8000
# Bucket, Endpunkt, Zugangsdaten und Cache stehen in config.yaml (Vorlage: config.example.yaml)
# Nur für `make clear-cache`, muss zu cache.dir in config.yaml passen
CACHE_DIR ?= .cache

PHP_IMAGE ?= php:8.4-cli
COMPOSER_IMAGE ?= composer:2
DOCKER_RUN := docker run --rm -v "$(CURDIR)":/app -w /app

# Lokales PHP/Composer verwenden, sonst auf Docker ausweichen
ifneq ($(shell command -v php 2>/dev/null),)
PHP := php
SERVE := php -S localhost:$(PORT) -t public router.php
else
PHP := $(DOCKER_RUN) $(PHP_IMAGE) php
SERVE := $(DOCKER_RUN) -it -p $(PORT):$(PORT) $(PHP_IMAGE) php -S 0.0.0.0:$(PORT) -t public router.php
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

config.yaml:
	@echo "config.yaml fehlt: cp config.example.yaml config.yaml und Zugangsdaten eintragen" >&2
	@exit 1

run: vendor/autoload.php assets config.yaml
	@echo "Scanner-Quartett: http://localhost:$(PORT)  (Cache: $(CACHE_DIR))"
	$(SERVE)

# Zwischengespeicherte Dateien aus dem Bucket löschen, z. B. nach einem neuen Analyser-Lauf
clear-cache:
	rm -rf "$(CACHE_DIR)"

# PHP-Syntax; shellcheck für das Installskript nur, wenn installiert (CI: .github/workflows/ci.yml)
lint:
	@find router.php public src templates -name '*.php' -print0 | xargs -0 -n1 $(PHP) -l
	@if command -v shellcheck >/dev/null; then shellcheck --severity=warning deploy/*.sh; fi

clean:
	rm -rf vendor public/assets

.PHONY: install assets run clear-cache lint clean
