# Proposal

## Why

Hoy cada agente se configura por páginas separadas (agentes, ajustes del agente,
MCP, bases de conocimiento, archivos) y la comunicación entre agentes es invisible
(el canal entre agentes es abierto y permanente, sin concepto de "conexión").
El usuario no tiene una vista única que le permita ver cómo está cableada su flota
de agentes ni desconectar/conectar piezas de un vistazo.

## What Changes

- **New**: pestaña «Grafo» en la barra de navegación con un lienzo visual de nodos
  (vista global por defecto, con filtro por agente o recurso y barra de búsqueda).
- **New**: nodos de agente, base de conocimiento, servidor MCP y carpeta FS
  compartido, con aristas de conexión entre nodos.
- **New**: arista «comunicación» agent↔agent como única conexión nueva de dominio:
  tabla `agent_connections` (pares normalizados, simétrica).
- **BREAKING** (`agent-communication`): un mensaje por el canal entre agentes pasa
  a exigir conexión explícita; sin arista, el envío se rechaza (web y API).
- La arista agent↔KB, agent↔MCP y agent↔FS reutilizan las tablas pivot existentes
  (`agent_knowledge_bases`, `agent_mcp_servers`, `agent_fs_mounts`) — la fuente de
  verdad es la misma que la página de ajustes del agente.
- **New**: persistencia de posiciones de nodos (tabla `graph_layouts`, un payload
  JSON por usuario).
- El lienzo se implementa con Vue 3 + @vue-flow/core montado dentro de una página
  Livewire; Bootstrap/Alpine/Echo no cambian.

## Capabilities

### New Capabilities

- `agent-graph`: vista de grafo global de agentes y recursos con aristas por tipo
  de conexión, filtros/búsqueda, persistencia de posiciones y edición desde el lienzo.

### Modified Capabilities

- `agent-communication`: la comunicación entre agentes pasa a exigir conexión explícita
  (arista agent↔agent); los escenarios actuales de entrega se mantienen como comportamiento
  por defecto solo cuando la conexión existe.

## Impact

- Web: nueva pestaña en el menú, nueva página Livewire (`Graph\Index`), componente Vue
  montado en ella (Vite build, bootstrap en `wire:navigate`).
- Backend: nueva tabla `agent_connections` y `graph_layouts`; `ChannelService` y
  `ChannelController` con la comprobación de conexión; el chat Livewire muestra solo
  pares conectados como destinatarios.
- Auditoría: eventos `agent.connection.created` / `agent.connection.removed` (mismo
  patrón que `knowledge_base.agent_connected`).
- Specs: `agent-graph` (nueva) y `agent-communication` (delta).
- Dependencias nuevas en `orchestrator/package.json`: `vue`, `@vue-flow/core`
  (+ `@vitejs/plugin-vue` o equivalente bajo vite-plus).
