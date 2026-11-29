# Tasks

## 1. Reinicio visible (AgentManager::restart)

- [x] 1.1 `AgentManager::restart()` emite `status.change(starting)` + `resolvePendingApprovals('agent-restarted')` tras el arranque — verificar test que el restart emite starting y marca resueltas las aprobaciones pendientes
- [x] 1.2 Recreate por cambio de política de restart: `needsMountRecreate()` incluye `restart` policy (unless-stopped vs no) — verificar test: toggle de auto_restart recrea el contenedor; toggle que no lo afecta no lo recrea

## 2. Coherencia web/API de dispatch

- [x] 2.1 Web `Detail::saveConfig()`: dispatch de `BridgeApplyConfig` cuando cambien model_id, system_prompt, auto_restart, mcp_server_ids (y mounts — ya lo hacen por separado); sin dispatch para internet_enabled/allowed_sites/working_dir/name — verificar test Livewire: cambiar auto_restart dispara BridgeApplyConfig; cambiar allowed_sites no lo dispara
- [x] 2.2 API `AgentController::update()`: misma condición de dispatch (eliminar always-restart) — verificar test API: cambio de allowed_sites no dispara BridgeApplyConfig; cambio de model_id sí

## 3. iOS

- [ ] 3.1 Botón de restart en `AgentDetailView` (paridad con web) + disabled durante starting — verificar build + botones en simulador
- [ ] 3.2 Contrato iOS: `POST /api/v1/agents/{id}/restart` — verificar test API: restart devuelve el agente actualizado con el estado starting

## 4. Verificación

- [ ] 4.1 Suite completa `php artisan test` + Swift tests — todos los tests existentes y nuevos pasan

## Workflow follow-up

- Tras la implementación, archivar el cambio siguiendo el workflow del proyecto.
