# Design

## Context

El agente Pi hoy se construye con dos redes — `taap-internal` (IP fija, internal:true, sin default route) y `taap-egress` (NAT bridge con gateway al host). El `http_proxy` env es solo guía. En vivo: `curl` sin env proxy a `github.com` → 200 desde el agente. El toggle `internet_enabled` solo limita el fragmento ACL squid; la ruta NAT queda siempre disponible, así que «Internet desactivado» es una ilusión de contención. La extensión de Pi no tiene idea de la identidad anti-bot del servidor destino: un challenge de Cloudflare llega como HTML opaco, lo que el agente presenta al usuario.

## Goals / Non-Goals

**Goals:**
- Aislamiento real: los agentes no tienen ruta NAT; toda salida es vía squid con la allowlist por agente (`*` o host listado).
- El toggle `internet_enabled` es gate efectivo (sin red NAT como válvula).
- Feedback claro cuando una página rechaza la conexión por bot-detection (el caso elpais.com).

**Non-Goals:**
- No se cambia el modelo de grants (fuera de scope).
- No se cambia la identidad de agente (fuera de scope).
- No se implementa un navegador headless real ni un proxy residencial — elpais.com queda documentado como limitación del modelo.
- No se cambia el Model Proxy ni el sistema de autenticación de agentes.

## Decisions

- **D1 — Quitar toda la ruta NAT de `taap-egress`.** Cambiar `AgentManager::specFor()` para que los agentes solo se adjunten a `taap-internal`. El proxy squid queda como única salida. Toda regla ACL por agente (sitios `*`/lista) se evalúa para trafico por squid. Alternativa descartada: gatearla solo por `internet_enabled` — la red se mantiene para los que tienen Internet, lo que deja intacta la ventana de bypass con `--net` agresivo. Alternativa descartada 2: solo quitar `taap-egress` para agentes sin Internet — igual no cubre agentes con Internet.
- **D2 — MCP HTTP y `host.docker.internal`: todo vía squid.** Servidores MCP HTTP externos deben tener sitio en la allowlist del agente o registrarse como `host` bajo regla squid explícita. `host.docker.internal:host-gateway` puede seguir para el caso local dev (solo cuando el operador lo desactiva explícitamente), pero no es el default en producción. Alternativa descartada: MCP vía squid con un puerto dedicado (complejidad nueva).
- **D3 — Bot-detection: extensión `taap-web-guard.ts` en Pi.** Hook en `tool_result`/`tool_call` (verificar soporte en Pi 1.6.0) que detecta contenido de challenge (Cloudflare (cf-challenge / cf-error), página 403 con marcadores de anti-bot, UA-block pages) y sustituye el resultado por un mensaje claro: «el sitio rechazó la conexión por reconocerlo como bot». Alternativa descartada: detección orquestador-side del contenido de `tool.result` (fragmenta los contratos y no cubre los demás runtimes dentro del mismo formato); se deja para un spike de documentación.
- **D4 — elpais.com como limitación conocida.** Se documenta en la ficha de despliegue: el anti-bot de elpais.com bloquea el cliente con 403/JS challenge consistente; no es un bug de TAAP. Propuesta futura: integración con fetcher externo o solución de servicios (fuera de scope).
- **D5 — Archivado de `per-agent-egress-allowlist`.** Este cambio deja `per-agent-egress-allowlist` marcado como tarea de cierre. Su spec se archive antes de este change merge (el spec consolidado pasa a `agent-lifecycle`).
- **D6 — Validación de fragmento ACL y extraHosts.** Se prueba que la ACL generada con un sitio (`elpais.com`) se parse sin error tras `squid -k reconfigure`; se actualizan los comentarios en `squid.conf` y `docs/deployment.md`.

## Risks / Trade-offs

- [Servidores MCP HTTP (producción) se rompen al quitar la red NAT] → Mitigación: nginx proxy para MCP o allowlist con sitios explícitos; documentado en despliegue.
- [`host.docker.internal` deja de funcionar en Docker Desktop] → Mitigación: verificar el mapeo (host-gateway) antes del cambio; extraHosts queda opt-in fuera del default.
- [El feedback de bot-detection puede confundirse con un fallo de red] → Mitigación: el mensaje distingue claramente («rechazado por el sitio» vs «no hay conexión»).
- [Con el NAT fuera, la solución «Internet como gate efectivo» puede preocupar — los agentes con Internet necesitan la ruta NAT] → Mitigación: Internet con lista de `*` sigue funcionando via squid; ningún sitio de Internet exige NAT directo.

## Migration Plan

1. Actualizar `specFor()` y `ExtraHosts` en el renderer; validar que el egress sea la única salida.
2. Regenerar fragmento y reconfigure squid; verificar que los agentes existentes (`*`) siguen alcanzando sitios externos a través del proxy.
3. Archivar `per-agent-egress-allowlist` tras `openspec validate` (lo ejecuta este cambio como tarea).
4. Actualizar docs de despliegue (Internet por agente + bot-detection + elpais.com).
5. Rollback: revertir `specFor()` (red `taap-egress` vuelve) y regenerar ACL + reconfigure.

## Open Questions

- ¿Verificar si Pi 1.6.0 soporta `tool_result` hook (la versión del contenedor)? — spike pre-implementación; sin esto, fallback: detección solo en extension de Pi por patrones explícitos en `bash` output.
- Si MCP HTTP usa squid con allowlist, ¿cómo se registran los sitios de servidores MCP como sitios de agente? — se resuelve en `design` del deploy.
