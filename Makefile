COMPOSER := docker run --rm --user "$$(id -u):$$(id -g)" -e COMPOSER_HOME=/tmp/composer -v "$(CURDIR):/app" composer:2
STAGE := dist/ember-wordpress

.PHONY: build lint test check-version lock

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

test: build
	bash tests/integration.sh

# The plugin header's version, which a release tag names.
check-version:
	@test "v$$(awk '/^ \* Version:/ {print $$3}' ember-wordpress.php)" = "$(VERSION)" || \
	  { echo "$(VERSION) is not the version in ember-wordpress.php" >&2; exit 1; }
