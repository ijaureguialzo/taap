# TAAP - The Agentic AI Playground
# Uso: make <objetivo>  (desde la raíz del repo)

COMPOSE = docker compose -f deploy/compose.yaml -f deploy/compose.traefik.yaml
DEPLOY_ENV = deploy/.env

.PHONY: help env build up seed down ps logs test lint images shell clean certs agents-start agents-stop agents-delete

help: ## Muestra esta ayuda
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-10s\033[0m %s\n", $$1, $$2}'

env: ## Crea deploy/.env a partir del ejemplo si no existe
	@test -f $(DEPLOY_ENV) || cp deploy/env.example $(DEPLOY_ENV)
	@echo "Revisa deploy/.env (APP_KEY, contraseñas)."

build: ## Construye las imágenes (orquestador + egress)
	$(COMPOSE) build

up: ## Arranca la pila en segundo plano
	$(COMPOSE) up -d

seed: ## Siembra la BD (solo 1ª vez: admin + proveedor/modelo de ejemplo)
	$(COMPOSE) exec -T orchestrator php artisan db:seed --force

down: ## Para y elimina la pila (los volúmenes de agentes persisten)
	$(COMPOSE) down

ps: ## Estado de la pila
	$(COMPOSE) ps

logs: ## Logs del orquestador
	$(COMPOSE) logs -f orchestrator

test: ## Tests del orquestador (PHP + JS)
	cd orchestrator && php artisan test
	cd orchestrator && npm run build >/dev/null

lint: ## Pint (PHP) + build de assets
	cd orchestrator && ./vendor/bin/pint --test
	cd orchestrator && npm run build >/dev/null

images: ## Construye las imágenes de agentes (Pi, Hermes, Claude, Codex, OpenCode)
	docker build -t taap/agent-pi:local agents/pi
	docker build -t taap/agent-hermes:local agents/hermes
	docker build -t taap/agent-claude:local agents/claude
	docker build -t taap/agent-codex:local agents/codex
	docker build -t taap/agent-opencode:local agents/opencode

shell: ## Shell en el orquestador
	$(COMPOSE) exec orchestrator sh

# Label Compose que pone el orquestador en los contenedores de agentes
# (specFor, agents-compose-project-grouping): carpeta propia en Docker
# Desktop + filtro unico para los targets de agentes. Los contenedores
# legacy (sin esta etiqueta) no se tocan.
AGENT_LABEL_FILTER = --filter label=com.docker.compose.project=taap-agents

agents-start: ## Arranca todos los contenedores de agentes etiquetados
	@IDS=$$(docker ps -aq $(AGENT_LABEL_FILTER)); \
	if [ -z "$$IDS" ]; then \
		echo "agents-start: sin contenedores de agentes etiquetados (nada que arrancar)"; \
	else \
		echo "agents-start: arrancando $$(echo "$$IDS" | wc -w | tr -d " ") contenedor(es)"; \
		docker start $$IDS; \
	fi

agents-stop: ## Detiene todos los contenedores de agentes etiquetados (datos intactos)
	@IDS=$$(docker ps -aq $(AGENT_LABEL_FILTER)); \
	if [ -z "$$IDS" ]; then \
		echo "agents-stop: sin contenedores de agentes etiquetados (nada que detener)"; \
	else \
		echo "agents-stop: deteniendo $$(echo "$$IDS" | wc -w | tr -d " ") contenedor(es)"; \
		docker stop $$IDS; \
	fi

agents-delete: ## Elimina todos los contenedores de agentes etiquetados (datos intactos)
	@IDS=$$(docker ps -aq $(AGENT_LABEL_FILTER)); \
	if [ -z "$$IDS" ]; then \
		echo "agents-delete: sin contenedores de agentes etiquetados (nada que eliminar)"; \
	else \
		echo "agents-delete: eliminando $$(echo "$$IDS" | wc -w | tr -d " ") contenedor(es) (binds y volúmenes intactos)"; \
		docker rm -f $$IDS; \
	fi

clean: ## Para la pila y elimina volúmenes (¡BORRA DATOS!)
	$(COMPOSE) down -v

certs:
	@cd deploy && traefik/crear_certs.sh "$${DOMAINS:-taap.test *.taap.test}"
