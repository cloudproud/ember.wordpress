SDK := 03cf36820c68b5cfca2aa6fb34fd80c27d6792b6
COMPOSER := docker run --rm --user "$$(id -u):$$(id -g)" -e COMPOSER_HOME=/tmp/composer -v "$(CURDIR):/app" composer:2
STAGE := dist/ember-wordpress

.PHONY: build lint test integration sdk lock

# The private release is mirrored as a tag so CI needs read access to this repository only.
sdk:
	@git cat-file -e $(SDK)^{commit} 2>/dev/null || git fetch --no-tags origin refs/tags/sdk-php/0.1.0
	rm -rf data/ember.php
	mkdir -p data/ember.php
	git archive $(SDK) | tar -xf - -C data/ember.php

lock: sdk
	$(COMPOSER) update --no-install --no-plugins --no-scripts

build: sdk
	$(COMPOSER) install --no-dev --no-plugins --no-scripts --optimize-autoloader
	rm -rf $(STAGE) dist/ember-wordpress.zip
	mkdir -p $(STAGE)
	cp -r ember-wordpress.php uninstall.php src vendor README.md $(STAGE)/
	cd dist && zip -q -X -r ember-wordpress.zip ember-wordpress

lint:
	$(COMPOSER) validate --strict --no-check-publish
	find src tests -name '*.php' -print0 | xargs -0 -n1 php -l
	php -l ember-wordpress.php && php -l uninstall.php

test: build lint
	bash tests/integration.sh

integration: build
	bash tests/integration.sh
