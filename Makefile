.DEFAULT_GOAL := help

export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)

COMPOSE := docker compose

.PHONY: help build up down sh logs install deptrac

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
