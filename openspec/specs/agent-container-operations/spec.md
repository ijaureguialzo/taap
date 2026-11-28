# agent-container-operations Specification

## Purpose

Agrupa los contenedores de agentes bajo su propia carpeta (`taap-agents`) en la vista de contenedores de Docker Desktop y ofrece operaciones docker-level de la flota (arrancar, parar, borrar, integrados con `make down` y `make clean`) en una sola acción, con retención de datos y confirmación explícita en la eliminación completa.

## Requirements

### Requirement: Agent containers grouped under the taap-agents project
Los contenedores de agentes SHALL crearse con las etiquetas `com.docker.compose.project=taap-agents` y `com.docker.compose.service=agent`, de modo que en Docker Desktop aparezcan bajo la carpeta `taap-agents` (separados de la carpeta `taap` de la pila) y distinguibles mediante filtro `--filter label=com.docker.compose.project=taap-agents`.

#### Scenario: New agent is created with the project labels
- **WHEN** el orquestador provisiona un agente nuevo
- **THEN** su contenedor lleva las etiquetas `com.docker.compose.project=taap-agents` y `com.docker.compose.service=agent`, además de las etiquetas `taap.*` existentes (`taap.managed`, `taap.agent`, `taap.instance`, `taap.runtime`)

#### Scenario: Stack and agents are distinguishable
- **WHEN** se inspecciona el etiquetado de los contenedores gestionados por TAAP
- **THEN** los agentes llevan `com.docker.compose.project=taap-agents` mientras los contenedores de la pila (postgres, egress, orchestrator, queue, traefik) llevan `com.docker.compose.project=taap`

### Requirement: Single-action start, stop and delete of all agent containers
El despliegue SHALL ofrecer los targets `make agents-start`, `make agents-stop` y `make agents-delete` que operan únicamente sobre los contenedores con la etiqueta `com.docker.compose.project=taap-agents`. `agents-stop` y `agents-delete` SHALL no alterar los datos de los agentes ni la base de datos; `agents-delete` SHALL eliminar solo los contenedores, dejando los binds y volúmenes intactos.

#### Scenario: Stop all agents with a single command
- **WHEN** el operador ejecuta `make agents-stop`
- **THEN** todos los contenedores de agentes etiquetados quedan detenidos y ningún otro contenedor (pila, agentes legacy sin etiqueta, otros) recibe ninguna operación

#### Scenario: Delete all agent containers without data loss
- **WHEN** el operador ejecuta `make agents-delete`
- **THEN** todos los contenedores de agentes etiquetados son eliminados y los datos (binds de datos, workspace, FS compartido, ACL de squid) permanecen en disco

#### Scenario: Empty fleet is a no-op
- **WHEN** no hay contenedores de agentes etiquetados
- **THEN** los targets terminan exitosamente sin error ni efectos secundarios

#### Scenario: Unlabeled legacy agents are untouched
- **WHEN** `make down` o `make clean` se ejecutan y existen contenedores de agentes legacy (sin etiqueta `com.docker.compose.project=taap-agents`)
- **THEN** los contenedores legacy no se eliminan ni se detienen (su borrado queda a cargo del operador)

### Requirement: Container operations are docker-level and may be undone by the reconciler
Las operaciones docker-level de los targets SHALL ser transitorias: el reconciler del bridge (cada ~60 s y al arrancar la pila, que respeta `auto_restart=true`) puede hacer volver a la siguiente fase un agente cuyo contenedor falta.

#### Scenario: Reconciler re-starts a stopped agent
- **WHEN** el operador ejecuta `make agents-stop` y el bridge está vivo
- **THEN** el reconciler puede reiniciar el contenedor del agente que debe estar vivo, reanudando la sesión desde el volumen persistido

### Requirement: Stack down also removes agent containers
`make down` SHALL eliminar los contenedores de agentes etiquetados (con los mismos filtros que los targets) además de apagar y eliminar la pila (`docker compose down`, sin `-v`). Los volúmenes nombrados y los datos del host (binds) SHALL permanecer tras el `down`.

#### Scenario: Stack down removes agents but keeps data
- **WHEN** el operador ejecuta `make down` con pila y contenedores de agentes activos
- **THEN** la pila y todos los contenedores de agentes etiquetados quedan eliminados, y `taap_pgdata` y las rutas de datos del host (`TAAP_AGENT_DATA_DIR`, `TAAP_FS_ROOT`, `TAAP_SQUID_DIR`) permanecen intactos

### Requirement: Clean asks for explicit confirmation before deleting
`make clean` SHALL mostrar al operador una lista explícita de los recursos que se borrarán (contenedores de agentes, pila, volumen de Postgres y las rutas de datos del host) y pedir confirmación explícita; si el operador rechaza o no confirma, no SHALL eliminar nada.

#### Scenario: Operator declines full deletion
- **WHEN** el operador rechaza la confirmación
- **THEN** ningún contenedor se elimina y ningún dato persistente se borra

### Requirement: Clean removes containers, volumes and host data
Tras confirmación, `make clean` SHALL eliminar los contenedores de agentes etiquetados, apagar y eliminar la pila con volúmenes (`docker compose down -v`) y eliminar las rutas de datos del host (`TAAP_SQUID_DIR`, `TAAP_AGENT_DATA_DIR` y `TAAP_FS_ROOT`, leídas de `deploy/.env` con los valores por defecto de compose como fallback).

#### Scenario: Operator confirms full deletion
- **WHEN** el operador confirma la eliminación completa
- **THEN** todos los contenedores (agentes y pila), el volumen de Postgres y las rutas de datos del host quedan eliminados, y la pila puede arrancar limpia con `make up`
