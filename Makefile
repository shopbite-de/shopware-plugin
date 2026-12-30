PHP_BIN=php
PHPUNIT=vendor/bin/phpunit
PHPCSFIXER=vendor/bin/php-cs-fixer
PSALM=vendor/bin/psalm --no-cache
CONTAINER=docker compose exec web

.PHONY: help
help: ## Show this help
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | sort | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-30s\033[0m %s\n", $$1, $$2}'

.PHONY: test
test: ## Run unit tests
	$(PHP_BIN) $(PHPUNIT)

.PHONY: test-administration
test-administration: ## Run the administration tests (Node 22.15 or newer)
	node --test tests/Administration/*.test.mjs

.PHONY: test-reservations
test-reservations: ## Table reservations against a running throwaway Shopware (settings: tests/EndToEnd/reservations.mjs)
	node tests/EndToEnd/reservations.mjs

.PHONY: test-ended-login
test-ended-login: ## A login that ends during a context change, against a running throwaway Shopware (settings: tests/EndToEnd/ended-login.mjs)
	node tests/EndToEnd/ended-login.mjs

.PHONY: cs-fix
cs-fix: ## Run php-cs-fixer to fix code style
	$(PHP_BIN) $(PHPCSFIXER) fix --config=.php-cs-fixer.dist.php --allow-risky=yes

.PHONY: cs-check
cs-check: ## Run php-cs-fixer in dry-run mode
	$(PHP_BIN) $(PHPCSFIXER) fix --config=.php-cs-fixer.dist.php --allow-risky=yes --dry-run --diff

.PHONY: psalm
psalm: ## Run psalm static analysis
	$(PHP_BIN) $(PSALM)

.PHONY: psalm-baseline
psalm-baseline: ## Run psalm static analysis
	$(PHP_BIN) $(PSALM) --set-baseline=psalm-baseline.xml

.PHONY: static-analysis
static-analysis: cs-check psalm ## Run all static analysis tools

.PHONY: check
check: static-analysis test test-administration ## Run all checks (cs-fix dry-run, psalm, tests)

install-shopware:
	$(CONTAINER) bin/console system:install -f

install-plugin:
	$(CONTAINER) composer req shopbite-de/shopware-plugin:dev-main --with-all-dependencies

activate-plugin:
	$(CONTAINER) bin/console plugin:refresh
	$(CONTAINER) bin/console plugin:install --clearCache --activate --reinstall ShopBitePlugin

init: install-shopware install-plugin activate-plugin
