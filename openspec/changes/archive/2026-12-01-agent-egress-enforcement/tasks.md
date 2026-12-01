# Tasks

## 1. Network architecture

- [x] 1.1 `AgentManager::specFor()`: agentes solo en `taap-internal` (sin red NAT `taap-egress`) — test: el contenedor del agente se crea con un solo network y no tiene ruta NAT
- [x] 1.2 `extraHosts`/`host.docker.internal`: decisión y revisión (no default en producción) — verificar que `host.docker.internal` no se adjunta sin justificación y que los hosts de MCP/modelos siguen funcionando vía squid
- [x] 1.3 Regenerar `taap-acl.conf` y `squid -k reconfigure` tras los cambios — verificar que squid arranca y el agente alcanza sitios de la allowlist (`*`) a través del proxy

## 2. Bot-detection feedback

- [x] 2.1 Extensión `taap-web-guard.ts` (Pi): detecta respuestas de bot-detection (Cloudflare challenge, marcadores de anti-bot) y sustituye el contenido por un mensaje claro — test en node: challenge 403 → mensaje claro; página normal → contenido intacto
- [x] 2.2 El sitio elpais.com queda documentado como limitación conocida del modelo en la ficha de despliegue — verificar en la doc que la nota referida existe y coincide con el comportamiento observado

## 3. Documentation and verification

- [x] 3.1 Actualizar `squid.conf` (comentarios), `docs/deployment.md` (Internet por agente + bot-detection) — verificar que las notas citadas en la doc existen y son coherentes con el código
- [x] 3.2 Suite completa `php artisan test` + tests Swift — todos los tests existentes y nuevos pasan

## Workflow follow-up

- Tras la implementación, archivar el cambio `per-agent-egress-allowlist` (completo pero sin archivar): `openspec validate per-agent-egress-allowlist` + archive.
- Tras la implementación de este cambio, archivar también este.
