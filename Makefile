.DEFAULT_GOAL := help

export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)

COMPOSE := docker compose
PROD_DOCKERFILE := docker/prod/Dockerfile

.PHONY: help build up down sh logs install deptrac \
	test test-unit test-integration test-functional behat \
	phpstan cs-check cs-fix coverage qa prod-build prod-size

help: ## Affiche cette aide
	@grep -hE '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-10s\033[0m %s\n", $$1, $$2}'

build: ## Construit les images
	$(COMPOSE) build

up: ## Démarre les services et attend qu'ils soient healthy
	$(COMPOSE) up -d --wait

down: ## Arrête les services
	$(COMPOSE) down

sh: ## Ouvre un shell dans le conteneur php
	$(COMPOSE) exec php bash

logs: ## Suit les logs des services
	$(COMPOSE) logs -f

install: ## Installe les dépendances Composer
	$(COMPOSE) exec php composer install

deptrac: ## Vérifie les règles d'architecture
	$(COMPOSE) exec php vendor/bin/deptrac analyse

test: test-unit test-integration test-functional behat ## Lance tous les tests

test-unit: ## Lance les tests unitaires (sans les autres services)
	$(COMPOSE) run --rm --no-deps php vendor/bin/phpunit --testsuite unit

test-integration: ## Lance les tests d'intégration
	$(COMPOSE) exec php vendor/bin/phpunit --testsuite integration

test-functional: ## Lance les tests fonctionnels
	$(COMPOSE) exec php vendor/bin/phpunit --testsuite functional

behat: ## Lance les scénarios Behat
	$(COMPOSE) exec php vendor/bin/behat

phpstan: ## Analyse statique (niveau max)
	$(COMPOSE) exec php bin/console cache:warmup --env=dev
	$(COMPOSE) exec php vendor/bin/phpstan analyse --memory-limit=512M

cs-check: ## Vérifie le style sans modifier les fichiers
	$(COMPOSE) exec php vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Corrige le style
	$(COMPOSE) exec php vendor/bin/php-cs-fixer fix

coverage: ## Vérifie la couverture du domaine par les tests unitaires (95 % minimum)
	$(COMPOSE) run --rm --no-deps php rm -f var/coverage/clover.xml
	$(COMPOSE) run --rm --no-deps php php -d pcov.enabled=1 vendor/bin/phpunit --testsuite unit --coverage-clover var/coverage/clover.xml
	$(COMPOSE) run --rm --no-deps php php bin/coverage-check.php var/coverage/clover.xml src/Domain

qa: cs-check phpstan deptrac test ## Lance tous les contrôles qualité

prod-build: ## Construit les images de production (rateflow-app:prod et rateflow-web:prod)
	docker build -f $(PROD_DOCKERFILE) --target app -t rateflow-app:prod .
	docker build -f $(PROD_DOCKERFILE) --target web -t rateflow-web:prod .

prod-size: ## Affiche la taille non compressée des images de production
	@for image in rateflow-app:prod rateflow-web:prod; do \
		printf '%-20s %s Mo\n' "$$image" "$$(docker/prod/image-size.sh $$image | awk '{ printf "%.1f", $$1 / 1000000 }')"; \
	done
