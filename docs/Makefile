.DEFAULT_GOAL := run

PYTHON := .venv/bin/python
SYSTEM_PYTHON ?= python3
PORT ?= 8000
# hide Material's notice about its successor Zensical on every run
export NO_MKDOCS_2_WARNING := 1
# same notice from properdocs (dependency of mkdocs-redirects)
export DISABLE_MKDOCS_2_WARNING := true

.venv/.installed: requirements.txt
	$(SYSTEM_PYTHON) -m venv .venv
	$(PYTHON) -m pip install --quiet --upgrade pip
	$(PYTHON) -m pip install --quiet -r requirements.txt
	touch $@

install: .venv/.installed

# local server with live reload
run: .venv/.installed
	$(PYTHON) -m mkdocs serve --dev-addr localhost:$(PORT)

# static site into site/, fails on broken links and warnings
build: .venv/.installed
	$(PYTHON) -m mkdocs build --strict

clean:
	rm -rf .venv site

.PHONY: install run build clean
