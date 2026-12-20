# TAAP - The Agentic AI Playground
# Uso: make <objetivo>  (desde la raíz del repo)

COMPOSE = docker compose -f deploy/compose.yaml -f deploy/compose.traefik.yaml
DEPLOY_ENV = deploy/.env

.PHONY: help env networks build up seed down ps logs test lint images shell clean certs agents-start agents-stop agents-delete

help: ## Muestra esta ayuda
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-10s\033[0m %s\n", $$1, $$2}'

env: ## Crea deploy/.env a partir del ejemplo si no existe
	@test -f $(DEPLOY_ENV) || cp deploy/env.example $(DEPLOY_ENV)
	@echo "Revisa deploy/.env (APP_KEY, contraseñas)."

build: ## Construye las imágenes (orquestador + egress)
	$(COMPOSE) build

networks: ## Crea las redes externas taap-internal/taap-egress si no existen
	@if docker network inspect taap-internal >/dev/null 2>&1; then \
		echo "networks: taap-internal ya existe"; \
	else \
		echo "networks: creando taap-internal (internal, 10.163.3.0/24)"; \
		docker network create --internal --subnet=10.163.3.0/24 taap-internal; \
	fi
	@if docker network inspect taap-egress >/dev/null 2>&1; then \
		echo "networks: taap-egress ya existe"; \
	else \
		echo "networks: creando taap-egress (NAT, 10.163.4.0/24)"; \
		docker network create --subnet=10.163.4.0/24 taap-egress; \
	fi

up: networks ## Arranca la pila en segundo plano (y espera a que todos los servicios sean healthy)
	$(COMPOSE) up -d --wait

seed: ## Siembra la BD (solo 1ª vez: admin + proveedor/modelo de ejemplo)
	$(COMPOSE) exec -T orchestrator php artisan db:seed --force

down: ## Para y elimina la pila Y los contenedores de agentes (datos intactos)
	@IDS=$$(docker ps -aq $(AGENT_LABEL_FILTER)); \
	if [ -n "$$IDS" ]; then \
		echo "down: eliminando $$(echo "$$IDS" | wc -w | tr -d " ") contenedor(es) de agentes etiquetados"; \
		docker rm -f $$IDS; \
	fi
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
	@set -a; \
	if [ -f deploy/.env ]; then . ./deploy/.env; fi; \
	set +a; \
	docker build --build-arg TAAP_NODE_VERSION=$${TAAP_NODE_VERSION:-24} \
	  --build-arg TAAP_PI_VERSION=$${TAAP_PI_VERSION:-1.6.0} \
	  -t "$${TAAP_PI_IMAGE:-taap/pi:local}" agents/pi; \
	docker build --build-arg TAAP_HERMES_BASE_IMAGE="$${TAAP_HERMES_BASE_IMAGE:-nousresearch/hermes-agent:stable}" \
	  -t "$${TAAP_HERMES_IMAGE:-taap/hermes:local}" agents/hermes; \
	docker build --build-arg TAAP_NODE_VERSION=$${TAAP_NODE_VERSION:-24} \
	  --build-arg TAAP_CLAUDE_CODE_VERSION=$${TAAP_CLAUDE_CODE_VERSION:-2.1.329} \
	  --build-arg TAAP_AGENT_SDK_VERSION=$${TAAP_AGENT_SDK_VERSION:-0.3.329} \
	  -t "$${TAAP_CLAUDE_IMAGE:-taap/agent-claude:local}" agents/claude; \
	docker build --build-arg TAAP_NODE_VERSION=$${TAAP_NODE_VERSION:-24} \
	  --build-arg TAAP_CODEX_VERSION=$${TAAP_CODEX_VERSION:-0.171.0} \
	  -t "$${TAAP_CODEX_IMAGE:-taap/agent-codex:local}" agents/codex; \
	docker build --build-arg TAAP_NODE_VERSION=$${TAAP_NODE_VERSION:-24} \
	  --build-arg TAAP_OPENCODE_VERSION=$${TAAP_OPENCODE_VERSION:-1.19.6} \
	  -t "$${TAAP_OPENCODE_IMAGE:-taap/agent-opencode:local}" agents/opencode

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

clean: ## ELIMINA TODO (pila + agentes + volúmenes + datos del host); pide confirmación
	@set -a; \
	if [ -f deploy/.env ]; then . deploy/.env; fi; \
	set +a; \
	SQUID_DIR="$${TAAP_SQUID_DIR:-/var/lib/taap/squid}"; \
	AGENTS_DIR="$${TAAP_AGENT_DATA_DIR:-/var/lib/taap/agents}"; \
	FS_ROOT="$${TAAP_FS_ROOT:-/var/lib/taap/fs}"; \
	IDS=$$(docker ps -aq $(AGENT_LABEL_FILTER)); \
	N=0; [ -n "$$IDS" ] && N=$$(echo "$$IDS" | wc -w | tr -d " "); \
	echo "clean: se eliminarán:"; \
	echo "  - $$N contenedor(es) de agentes (taap-agents) y sus datos del host"; \
	echo "  - la pila taap (postgres, egress, orchestrator, queue, traefik)"; \
	echo "  - el volumen de Postgres (taap_pgdata)"; \
	echo "  - los datos del host:"; \
	echo "      $$SQUID_DIR"; \
	echo "      $$AGENTS_DIR"; \
	echo "      $$FS_ROOT"; \
	echo ""; \
	read -p "¿Eliminar TODO esto? (y/N) " ans; \
	if [ "$$ans" != "y" ] && [ "$$ans" != "Y" ]; then \
		echo "clean: cancelado por el operador; nada se ha eliminado"; \
		exit 1; \
	fi; \
	if [ -n "$$IDS" ]; then docker rm -f $$IDS; fi; \
	$(COMPOSE) down -v; \
	for d in "$$SQUID_DIR" "$$AGENTS_DIR" "$$FS_ROOT"; do \
		if [ -z "$$d" ] || [ "$$d" = "/" ] || [ "$$d" = "//" ] || [ "$$d" = "/." ] || [ "$$d" = "/./" ]; then \
			echo "clean: ruta no válida ignorada: '$$d'"; \
			continue; \
		fi; \
		case "$$d" in \
			/*) rm -rf -- "$$d" && echo "clean: eliminado: $$d" ;; \
			*) echo "clean: ruta relativa ignorada: '$$d'" ;; \
		esac; \
	done

certs:
	@cd deploy && traefik/crear_certs.sh "$${DOMAINS:-taap.test *.taap.test}"
