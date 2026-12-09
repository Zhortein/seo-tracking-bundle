# —— 🛠️ Configuration ————————————————————————————————————————————————————————————————
.DEFAULT_GOAL := help
.PHONY: help build csfixer phpstan installdeps updatedeps composer test

PHP_IMAGE := zhortein-seo-tracking-tools:php86
DOCKER_VOLUME := -v "$(PWD)":/app -w /app
TTY := $(shell test -t 0 && echo -it)
DOCKER_RUN := docker run --rm $(TTY) --user $(shell id -u):$(shell id -g) -e COMPOSER_HOME=/tmp/composer $(DOCKER_VOLUME) $(PHP_IMAGE)


## —— 🎵 🐳 Zhortein's SEO Tracking Bundle Makefile 🐳 🎵 ——————————————————————————————————
help: ## 📖 Show available commands
	@echo ""
	@echo "📖 Available make commands:"
	@echo ""
	@grep -E '(^[a-zA-Z0-9\./_-]+:.*?##.*$$)|(^##)' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}{printf "\033[32m%-30s\033[0m %s\n", $$1, $$2}' \
		| sed -e 's/\[32m##/[33m/'

## —— 🐳 Docker-based Composer actions ————————————————————————————————————————————
build: ## Build the PHP tooling image
	docker build -t $(PHP_IMAGE) docker

installdeps: build ## Install Composer deps in container
	$(DOCKER_RUN) composer install

updatedeps: build ## Update Composer deps in container
	$(DOCKER_RUN) composer update

composer: ## Run composer in container (usage: make composer ARGS='update')
	$(DOCKER_RUN) composer $(ARGS)

## —— 🧪 QA tools ———————————————————————————————————————————————————————————————————————————
csfixer: ## Run PHP-CS-Fixer on src/ and tests/
	$(DOCKER_RUN) vendor/bin/php-cs-fixer fix src --rules=@Symfony --verbose
	$(DOCKER_RUN) vendor/bin/php-cs-fixer fix tests --rules=@Symfony --verbose

phpstan: ## Run PHPStan static analysis
	$(DOCKER_RUN) vendor/bin/phpstan analyse -c phpstan.neon --memory-limit=1G

test: ## Run PHPUnit
	$(DOCKER_RUN) vendor/bin/phpunit
