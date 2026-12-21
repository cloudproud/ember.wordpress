COMPOSER := docker run --rm --user "$$(id -u):$$(id -g)" -e COMPOSER_HOME=/tmp/composer -v "$(CURDIR):/app" composer:2
STAGE := dist/ember-wordpress

.PHONY: build lint test integration lock

lock:
	$(COMPOSER) update --no-install --no-plugins --no-scripts

build:
	$(COMPOSER) install --no-dev --no-plugins --no-scripts --optimize-autoloader
	rm -rf $(STAGE) dist/ember-wordpress.zip
	mkdir -p $(STAGE) data
	cp -r ember-wordpress.php uninstall.php src vendor README.md $(STAGE)/
	cd dist && zip -q -X -r ember-wordpress.zip ember-wordpress -x '*/.git/*' '*/.git'

lint:
	$(COMPOSER) validate --strict --no-check-publish
	find src tests -name '*.php' -print0 | xargs -0 -n1 php -l
	php -l ember-wordpress.php && php -l uninstall.php

test: build lint
	bash tests/integration.sh

integration: build
	bash tests/integration.sh
