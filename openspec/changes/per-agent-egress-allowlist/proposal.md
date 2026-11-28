# Proposal

## Why

Los agentes salen a Internet por un proxy squid con una allowlist **global** de hosts de modelo: el interruptor de Internet por agente no da salida real (el proxy deniega todo lo que no es modelo) y no hay forma de configurar por agente a qué sitios puede salir. Resultado: un agente que necesita un host extra (una API de documentación, un espejo de código, un feed) no puede alcanzarlo, y el toggle de Internet da una falsa sensación de acceso libre.

## What Changes

- **New**: lista de sitios permitidos por agente (hostnames), editable en la configuración del agente (web, iOS y API), almacenada en JSON en la fila del agente.
- `internet_enabled` se convierte en **puerta maestra**: si está desactivado, la lista se ignora por completo (solo hosts de modelo). Si está activado: lista vacía → solo hosts de modelo; una única entrada literal `*` → cualquier sitio; si no, exactamente los sitios listados. Los hosts de modelo están siempre permitidos, con o sin lista.
- Editar la lista (o el toggle) regenera el fragmento ACL del proxy squid y ejecuta `squid -k reconfigure` — **sin recrear ni reiniciar el contenedor**.
- Auditoría (admin): el cambio de lista se registra como `agent.sites.changed` con el valor anterior y el nuevo.

## Capabilities

### New Capabilities

(Ninguna — la allowlist por agente se encuadra dentro de los requisitos existentes de acceso a Internet por agente.)

### Modified Capabilities

- `agent-lifecycle`: el requisito «Per-agent Internet access» pasa de «activar/desactivar Internet» a una puerta maestra + allowlist de sitios por agente (+ `*`).
- `ios-client`: el requisito «Agent configuration» pasa a incluir la lista de sitios permitidos, con validación idéntica a la web.

## Impact

- Web: ficha del agente (sección «Sitios permitidos» en Configuración), validación, guardado → reconfigurar egress; auditoría para admins.
- API v1: payload nuevo `allowed_sites` + validación en store/update.
- iOS: DTOs, ApiClient y `AgentSettingsSheet` (paridad con web).
- Migración: `agents.allowed_sites` (JSON, default `[]`).
- `EgressSync`: genera ACLs y reglas por agente; elimina la ACL `taap_internet` (no usada).
- `squid.conf` y docs de despliegue: comentarios y notas actualizados (la allowlist de hosts de modelo sigue siendo global).
- Tests: unidad de validación, fragmento ACL regenerado, iOS parity.
