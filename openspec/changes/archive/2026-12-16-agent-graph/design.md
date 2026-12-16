# Design

## Context

See proposal.md - Why. El sitio devuelve cada agente por páginas separadas y la
comunicación entre agentes es un canal abierto (`Chat.sendToAgent` →
`ChannelService::send` → `AgentChannelSend` → `ChannelMessageDispatcher`).
Toda la maquinaria de configuración ya existe en `app/Livewire/Agents/Settings.php`
y en `app/Http/Controllers/Api/AgentController.php` (sync de `mcp_server_ids`,
toggle de KB con reinicio, picker FS con reinicio). El grafo reutiliza esas
ventanas, no la UI.

## Goals / Non-Goals

**Goals:**
- Pestaña «Grafo» con un lienzo de nodos/aristas editable y real-time.
- Unir/desconectar las 4 tipologías de conexión desde el lienzo.
- Persistencia de posiciones por usuario.
- Filtro por tipo de nodo + búsqueda.
- Canal entre agentes gated por conexión explícita.

**Non-Goals:**
- Vista de grafo por agente concreto (no «Zoom al agente»), solo global + filtro.
- Edición de agentes/KB/MCP/carpeta desde el lienzo (la creación queda en sus
  páginas propias).
- Ver de conexiones dirigidas (la arista agent↔agent es simétrica).
- Enforce de permisos de conexión en API para recursos no soportados hoy.

## Decisions

### D1 — Vue 3 + @vue-flow/core embebido en una página Livewire
Vue 3 + `@vue-flow/core` (la librería oficial de vueflow.dev; el motor `@xyflow/system`
detrás). Alternativas evaluadas:
- **@xyflow/system + render propio en JS vanilla**: reimplementar handles/aristas/minimapa
  a mano; gana control pero pierde todo el valor de Vue Flow. Descartado.
- **Grafo 100% vanilla (SVG/canvas)**: cero dependencias pero reimplementar pan/zoom,
  selección y aristas; descartado.

`@vitejs/plugin-vue` (o equivalente bajo vite-plus) compila los componentes SFC.
La página Livewire (`Graph\Index`) renderiza el canvas con un `<div data-agent-graph>`
inyectando el payload JSON inicial (`nodes`, `edges`, `layout`, `can_write` para copias).
El componente Vue se monta al entrar a la página y se destruye al navegar fuera
(mismo patrón de `livewire:navigated` que usa `app.js`).

Decisión: Vue dentro de la SPA Livewire exige que el montaje viva detrás del evento
`livewire:navigated` y no del `DOMContentLoaded` inicial — el swap de SPA crea
DOM nuevo. Al desmontar (nav a otra página) Vue queda destruido y la próxima entrada
reinicializa limpio.

### D2 — La página es una Livewire component que se comunica con el Vue app
Livewire maneja la data (render()), las mutaciones (método público → Livewire → respuesta JSON / flash) y la autorización existente. El Vue app llama a métodos Livewire con
`$wire.call('createNode', ...)` (o `wire:click` en botones del panel). Las
respuestas de Laravel viajan como `$wire` updates — el canvas se refresca desde
el servidor, no desde estado local.

Alternativa descartada: una API REST dedicada solo para el grafo — añade una capa
duplicada a web y iOS y duplicaría los audit logs. Se acotan las mutaciones al
Livewire para que web y iOS sigan compartiendo la fuente de verdad existente.

### D3 — Nodos con identidad compuesta; aristas derivadas del par de nodos
| Nodos | Identity |
|---|---|
| agent | `agent:{id}` |
| knowledge-base | `kb:{id}` |
| mcp-server | `mcp:{id}` |
| fs-folder | `fs:{path}` (ruta canónica desde /fs) |

Aristas derivadas del par de nodos (no hay registro de aristas explícito):

| Par admisible | Tipo de arista | Fuente de verdad | Acción en crear |
|---|---|---|---|
| agent↔agent | comunicación | `agent_connections` (nueva) | crear pivot row |
| agent↔KB | knowledge-base | `agent_knowledge_bases` | crear pivot row; reinicio del agente |
| agent↔MCP | mcp-server | `agent_mcp_servers` | sync de `mcp_server_ids`; reinicio |
| agent↔FS | fs-mount | `agent_fs_mounts` | crear mount (modo por defecto `read_write`); reinicio |

Un par no admisible (p. ej. KB→MCP, KB→FS) simplemente se ignora — el handle se oculta o el connect falla con error UI. La arista agent↔FS se estiliza por modo
(`disabled` = tenue; `read_only` = trazo intermitente; `read_write` = sólido).

Alternativa: celda explícita `graph_edges` — descartada: duplica la verdad de las pivot tables.

### D4 — Tabla nueva `agent_connections` (pared simétrica)
```
agent_connections:
  id            bigint PK
  agent_id      fk agents
  peer_agent_id fk agents
  created_at    timestamp
  unique(agent_id, peer_agent_id)  -- orden normalizado (min(id), max(id))
```
Normalizado: `agent_id < peer_agent_id` siempre. `created_at` no `updated_at` (no se necesita).
El par normalizado garantiza unicidad y evita duplicados en ambos sentidos.

### D5 — Sincronización grafo↔ajustes (mismas tablas)
El grafo es una superficie de edición de las mismas tablas:
- Toggle KB/MCP/FS desde el grafo usa exactamente el mismo código que la página de
  ajustes (mismo reinicio, mismo audit log).
- El grafo se refresca cuando el usuario navega a la página (el render() relee
  de la DB). No se propaga entre pestañas abiertas (no hay WebSocket para cambios
  de grafo — el status de agente sí es live, ver D8).

### D6 — Persistencia de posiciones: tabla `graph_layouts`
```
graph_layouts:
  id          bigint PK
  user_id     fk users (UNIQUE)
  payload     JSON  -- {"agent:1": {"x": 120, "y": 260}, ...}
  updated_at  timestamp
```
Un id por usuario; `payload` JSON con las posiciones de los nodos visibles.
El usuario es el dueño de la fila. El reset es una escritura vacía del payload.

Alternativas: columna en `users` (simple pero acopla la tabla de usuarios; descartada);
guardar layout en el browser (simple pero no portable entre dispositivos; descartada).

### D7 — Canal gated por conexión explícita
`ChannelService::send()` verifica que exista la conexión antes de encolar el job:
- Si no existe: `RuntimeException('Los agentes no tienen conexión explícita')` →
  el chat web muestra `chat.channel_unconnected`; la API responde **403**.
- La arista agent↔agent solo se crea entre pares **del mismo propietario**
  (misma regla que la comprobación existente en el canal). El admin ve todas las
  conexiones pero no puede crear aristas entre pares de ajenos (misma regla).
- El dropdown de destinatarios del chat Livewire muestra solo pares conectados.

### D8 — Estado en vivo por Reverb (mismo patrón que todo lo demás)
El componente Vue se suscribe a `agent.{id}` por cada agente visible (patrón de
`subscribeAgent` en `app.js`) y actualiza el badge del nodo sin reload. Si Reverb está
tuvio no (no configurado), el canvas simplemente muestra el último estado del render.

### D9 — Renderizado de nodos/aristas: renderers custom de Vue Flow
- `agent` node: header con avatar (o icono por runtime) + nombre + status badge.
  El badge es el único elemento que cambia en vivo (los demás por render).
- `knowledge-base` node: título + descripción (truncated).
- `mcp-server` node: nombre + icono de transporte (stdio/HTTP).
- `fs-folder` node: nombre + ruta + badge de modo.

Aristas: `communication` (azul, iconos de ambos lados), `knowledge-base` (libro),
`mcp-server` (plug), `fs-folder` (carpeta, estilo por modo).

### D10 — Filtro y búsqueda en el cliente
El filtro vive en el estado del componente Vue (no en Livewire): búsqueda por
labels de nodo (case-insensitive), filtro por tipo de nodo (agent/KB/MCP/FS).
No empuja estado al servidor — el canvas simplemente oculta nodos/aristas que no
coinciden; las posiciones persistidas se conservan.

## Risks / Trade-offs

- **[Vue en stack Livewire]** Mantener un framework Vue dentro de una página Livewire
  requiere cuidados en el montaje/desmontaje (SPA `wire:navigate`). Mitigación:
  patrón existente (`livewire:navigated`), montaje explícito en el `<div>` y
  destrucción al salir.
- **[Build con vite-plus]** Vite+ es un wrapper de Vite; `@vitejs/plugin-vue` funciona
  con el plugin/toolchain estándar (documentado: «Standard Vite configuration»), pero hay que
  verificar que el compile de SFC no choca con Rolldown/oxc. Mitigación: un smoke test
  del build al hacer la tarea.
- **[Performance con muchos nodos]** Un grafo global con 50 nodos + decenas de aristas puede
  hacerse pesado. Mitigación: Vue Flow maneja bien pan/zoom con cientos de nodos (virtualizado);
  el payload inicial se reduce a los nodos visibles (admin incluye todos los agentes).
- **[Restart por cada toggle]** La KB/FS/MCP desde el grafo dispara reinicio del agente como
  en el ajustes. Riesgo: varios reinicios seguidos mientras el usuario arrastra nodos.
  Mitigación: cambios de conexión son acciones explícitas (botón/toggle), no de arrastre;
  el layout se persiste con debounce (300ms) sin reinicio.
- **[Reinicios globales]** Un toggle de MCP reinicia el agente aunque el usuario solo cambió
  la arista en el grafo. Es el comportamiento existente; se mantiene para equivalencia.
- **[Conexión eliminada por competición en el canal]** El canal valida en el job y al enviar;
  la carrera (importar, borrar) se detecta al enviar, no al enviar.

## Migration Plan

- La migración `agent_connections` crea automáticamente una conexión para **todo par
  de agentes del mismo propietario** (backfill) para preservar el comportamiento actual del canal.
- `graph_layouts` no necesita backfill.
- Sin cambios iOS (la API se extiende aditivamente con la conexión en el payload si se muestra después).
- Rollback: `php artisan migrate:rollback` (las tablas se pueden borrar sin datos irrecuperables).

## Open Questions

No hay preguntas abiertas que cambiar el approach o los specs. Posibles ajustes
post-implementación (no requieren cambios en este plan):
- Modo «vw al agente» / agrupar por runtime.
- Teclado para seleccionar arista y eliminar (vista con permisos de edición).
- Conexiones entre agentes de ajenos para admins (hoy bloqueadas por propietario).
