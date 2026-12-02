.DEFAULT_GOAL := help

export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)

COMPOSE := docker compose
PROD_DOCKERFILE := docker/prod/Dockerfile

# Déploiement AWS (infra/README.md)
AWS_REGION ?= eu-west-3
TAG ?= $(shell git rev-parse --short HEAD)
# Images poussées par prod-push (deploy.sh n'y met que celles absentes d'ECR)
PROD_IMAGES ?= app web

# Terraform et TFLint : binaires locaux s'ils sont installés, images Docker épinglées sinon
TERRAFORM_VERSION := 1.17.2
TFLINT_VERSION := v0.60.0
TF_DIRS := infra/bootstrap infra/prod
TERRAFORM ?= $(if $(shell command -v terraform),terraform,docker run --rm -u $(HOST_UID):$(HOST_GID) -e HOME=/tmp -v $(CURDIR):/workspace -w /workspace hashicorp/terraform:$(TERRAFORM_VERSION))
TFLINT ?= $(if $(shell command -v tflint),tflint,docker run --rm -u $(HOST_UID):$(HOST_GID) -e TFLINT_PLUGIN_DIR=/workspace/.tflint.d/plugins -v $(CURDIR)/infra:/workspace -w /workspace ghcr.io/terraform-linters/tflint:$(TFLINT_VERSION))

.PHONY: help build up down sh logs install deptrac \
	jwt-keys test test-db test-unit test-integration test-functional behat \
	phpstan cs-check cs-fix coverage qa prod-build prod-size prod-push \
	tf-fmt tf-validate tf-lint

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

jwt-keys: ## Génère la paire de clés JWT dans config/jwt/ si elle n'existe pas (jamais commitée)
	$(COMPOSE) exec php bin/console lexik:jwt:generate-keypair --skip-if-exists
	$(COMPOSE) exec php chmod 600 config/jwt/private.pem

deptrac: ## Vérifie les règles d'architecture
	$(COMPOSE) exec php vendor/bin/deptrac analyse

test: test-unit test-integration test-functional behat ## Lance tous les tests

test-unit: ## Lance les tests unitaires (sans les autres services)
	$(COMPOSE) run --rm --no-deps php vendor/bin/phpunit --testsuite unit

test-db: ## Crée la base de test si besoin et lui applique les migrations
	$(COMPOSE) exec php bin/console doctrine:database:create --if-not-exists --env=test
	$(COMPOSE) exec php bin/console doctrine:migrations:migrate --no-interaction --env=test

test-integration: test-db jwt-keys ## Lance les tests d'intégration
	$(COMPOSE) exec php vendor/bin/phpunit --testsuite integration

test-functional: test-db jwt-keys ## Lance les tests fonctionnels
	$(COMPOSE) exec php vendor/bin/phpunit --testsuite functional

behat: jwt-keys ## Lance les scénarios Behat
	$(COMPOSE) exec php vendor/bin/behat

phpstan: ## Analyse statique (niveau max)
	$(COMPOSE) exec php bin/console cache:warmup --env=dev
	$(COMPOSE) exec php vendor/bin/phpstan analyse --memory-limit=512M

cs-check: ## Vérifie le style sans modifier les fichiers
	$(COMPOSE) exec php vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Corrige le style
	$(COMPOSE) exec php vendor/bin/php-cs-fixer fix

coverage: test-db jwt-keys ## Couverture par couche (unit, integration, functional), seuils config/coverage-thresholds.php, rapport var/coverage/html/
	@# Cache de test vidé : les compiler passes ne sont couvertes que si le conteneur est recompilé (comme en CI)
	$(COMPOSE) exec php rm -rf var/coverage var/cache/test
	$(COMPOSE) exec php php -d pcov.enabled=1 vendor/bin/phpunit --testsuite unit,integration,functional \
		--coverage-clover var/coverage/clover.xml --coverage-html var/coverage/html
	$(COMPOSE) exec php php bin/coverage-check.php var/coverage/clover.xml

qa: cs-check phpstan deptrac test ## Lance tous les contrôles qualité

prod-build: ## Construit les images de production (rateflow-app:prod et rateflow-web:prod)
	docker build -f $(PROD_DOCKERFILE) --target app -t rateflow-app:prod .
	docker build -f $(PROD_DOCKERFILE) --target web -t rateflow-web:prod .

prod-size: ## Affiche la taille non compressée des images de production
	@for image in rateflow-app:prod rateflow-web:prod; do \
		printf '%-20s %s Mo\n' "$$image" "$$(docker/prod/image-size.sh $$image | awk '{ printf "%.1f", $$1 / 1000000 }')"; \
	done

# Lancé par le déploiement continu (infra/scripts/deploy.sh, rôle OIDC) ou par un humain avec ses
# identifiants AWS, une fois infra/prod appliqué (dépôts ECR créés)
prod-push: prod-build ## Pousse les images de production dans ECR (tag : TAG, SHA git court par défaut)
	@account=$$(aws sts get-caller-identity --query Account --output text) || exit 1; \
	registry="$$account.dkr.ecr.$(AWS_REGION).amazonaws.com"; \
	aws ecr get-login-password --region $(AWS_REGION) | docker login --username AWS --password-stdin "$$registry" || exit 1; \
	for image in $(PROD_IMAGES); do \
		docker tag "rateflow-$$image:prod" "$$registry/rateflow-$$image:$(TAG)" \
			&& docker push "$$registry/rateflow-$$image:$(TAG)" || exit 1; \
	done; \
	echo "Images poussées avec le tag $(TAG)"

tf-fmt: ## Formate le code Terraform
	$(TERRAFORM) fmt -recursive infra

tf-validate: ## Vérifie le format et valide infra/ (sans backend ni identifiants AWS)
	$(TERRAFORM) fmt -check -recursive infra
	@for dir in $(TF_DIRS); do \
		echo "== $$dir"; \
		$(TERRAFORM) -chdir=$$dir init -backend=false -input=false && \
		$(TERRAFORM) -chdir=$$dir validate || exit 1; \
	done
	@for dir in $(TF_DIRS); do \
		echo "== test $$dir"; \
		$(TERRAFORM) -chdir=$$dir test || exit 1; \
	done

tf-lint: ## Analyse infra/ avec TFLint
	cd infra && $(TFLINT) --init
	@# --config est relatif au répertoire de --chdir
	@for dir in $(notdir $(TF_DIRS)); do \
		echo "== infra/$$dir"; \
		(cd infra && $(TFLINT) --chdir=$$dir --config=../.tflint.hcl) || exit 1; \
	done
