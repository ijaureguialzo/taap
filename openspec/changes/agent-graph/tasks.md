# Tasks

## 1. Data model

- [x] 1.1 Create the `agent_connections` migration with normalized pair uniqueness (`agent_id < peer_agent_id`, unique index on `(agent_id, peer_agent_id)`) and an Artisan-managed backfill that creates a connection for every same-owner pair of existing agents; verify via migration run + model factory + a Pest test that the pair is unique and normalized.
- [x] 1.2 Create the `graph_layouts` migration (one row per user, JSON payload keyed by node id) and the model with `payload` cast; verify via `php artisan migrate:fresh` and a model factory + Pest test.

## 2. Server-side logic

- [x] 2.1 Implement the graph data payload builder (agents visible to the user, accessible KBs, MCP catalog, FS mounts with modes, edges derived from the pivot tables and `agent_connections`); verify with a Pest test returning the expected nodes/edges for a fixture user.
- [x] 2.2 Implement the Livewire `Graph\Index` component with methods to create/remove a connection (communication, KB, MCP, FS) preserving the existing restart/audit behavior of the settings page; verify with Pest tests (create/remove/sync semantics, audit events, permission checks).
- [x] 2.3 Enforce the connection in `ChannelService::send()` (RuntimeException when no pair exists), filter the chat recipient dropdown to connected pairs, return 403 from the API channel endpoint, and verify with Pest tests.

## 3. Frontend build (Vue 3 + Vue Flow)

- [x] 3.1 Add `vue`, `@vue-flow/core` and `@vitejs/plugin-vue` to `orchestrator/package.json`, register the plugin in `vite.config.js`, and verify `npm run build` succeeds.
- [x] 3.2 Create the `AgentGraph` Vue SFC (node renderers: agent with live status badge, knowledge-base, MCP server, FS folder; typed edges with per-mode FS styles); verify the SFC compiles in the build and renders in a temporary mount.

## 4. Livewire page + integration

- [x] 4.1 Add the `graph` route, nav entry «Grafo» in the layout, and i18n strings (es/en/eu); verify the nav shows the tab and the route responds 200 (authenticated), 302 (guest).
- [x] 4.2 Wire the Vue mount inside the blade (`data-agent-graph` div, initial payload injection, init/destroy on `livewire:navigated`); verify the graph mounts on hard load and after SPA navigation without double-mounting (including Back/Forward).
- [x] 4.3 Build the side panel (detail, connect/disconnect actions for each node, folder picker for FS, reset-layout control); verify the panel renders for each node type and the actions dispatch to the correct Livewire methods.

## 5. Canvas interactions

- [x] 5.1 Implement drag + debounced persist of node positions to `graph_layouts` (restore on every visit, reset action); verify by dragging a node, leaving the page and returning — the position is restored, and reset re-lays out the canvas.
- [x] 5.2 Implement edge creation by drag between compatible node pairs (agent↔agent, agent↔KB, agent↔MCP, agent↔FS) with duplicate-edge and invalid-pair handling; verify by creating and deleting each edge type from the canvas.
- [x] 5.3 Implement the search field and type filter (agent/KB/MCP/FS) that hide non-matching nodes and edges without losing persisted state; verify by typing/filtering in the canvas.
- [x] 5.4 Subscribe to agent events (`agent.{id}`) and update the node badge live on status change; verify by watching a status change (or simulated event) update the badge without reload.

## 6. Verification and docs

- [x] 6.1 Run the full suite (`php artisan test`, Pint, `npm run build`) and fix any failures; verify all tests pass and the build is clean.
- [x] 6.2 Document the graph page in `docs/` (one short paragraph in the web docs if it exists) and verify the doc command/path is accurate.

## Workflow follow-up

- Archive the change after review (via the openspec archive skill) and confirm the specs are synced.
