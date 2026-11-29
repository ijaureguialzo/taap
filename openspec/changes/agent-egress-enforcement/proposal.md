# Proposal

## Why

El aislamiento de red de los agentes no es real: cada agente se adjunta siempre a la red `taap-egress` (NAT bridge) además de `taap-internal`, aunque `internet_enabled` esté desactivado o la lista de sitios permita solo hosts de modelo. Cualquier herramienta que ignore `http_proxy` (p. ej. `curl` sin env proxy, clientes Node/Python que no respetan las variables) alcanza Internet directamente, sin pasar por squid y sin que la allowlist intervenga. El toggle «Internet desactivado» es una ilusión de contención. Además, cuando una página rechaza la conexión porque detecta un bot (el caso concreto de elpais.com, que contesta 403 con un challenge de Cloudflare incluso con allowlist completa y UA de navegador), el usuario recibe el HTML del challenge como si fuera contenido legible, sin explicación de qué pasó.

## What Changes

- **BREAKING (arquitectura de red)**: los agentes NO se adjuntan a la red NAT `taap-egress`; solo están en `taap-internal` (sin ruta por defecto) y todo flujo sale por squid (`taap-internal` + proxy). Los hosts de modelo y los sitios de la allowlist siguen funcionando vía squid; Internet completo pasa a requerir el sitio en la allowlist (`*`).
- El toggle `internet_enabled` queda como gate efectivo del fragmento ACL (sin red NAT de por medio).
- Servidores MCP HTTP y `host.docker.internal` se mueven al modelo «todo vía squid con regla explícita» (o a la tabla de allowlist por agente); el comentario histórico «en producción los servidores MCP HTTP requieren salida» se reevalúa en el diseño.
- **New**: extensión `taap-web-guard.ts` (Pi) que detecta respuestas de bot-detection (Cloudflare challenge, 403 con marcadores de anti-bot) y presenta al usuario un mensaje claro («la página rechaza clientes automáticos; no se pudo leer el contenido») en lugar del HTML bruto. El caso elpais.com queda documentado como limitación conocida del modelo (herramienta automatizada vs anti-bot de terceros).
- El cambio `per-agent-egress-allowlist` (completo, no archivado) se archiva como tarea de cierre de este cambio.

## Capabilities

### New Capabilities

(Ninguna — las dos exigencias nuevas viven dentro del requisito existente de acceso a Internet por agente.)

### Modified Capabilities

- `agent-lifecycle`: «Per-agent Internet access» — contención real vía squid (sin NAT) + feedback cuando una página rechaza al cliente como bot.

## Impact

- `AgentManager::specFor()` / provisioning: quitar la red `taap-egress` de los agentes (solo `taap-internal`); revisar `extraHosts`/`host.docker.internal`.
- `EgressSync` / `squid.conf`: el fragmento ACL ya cobre los hosts de modelo + allowlist por agente; se valida que el egress sea la **única** salida.
- `.openspec.yaml` de archive: archivar `per-agent-egress-allowlist` como tarea de cierre.
- Docs de despliegue: notas de Internet por agente, elpais.com documentado como caso conocido (limitación del modelo, no del cableado).
- Tests: configuración de red de los agentes (sin `taap-egress`), parseo de ACL, contenido de emails de bot-detection (Pi).
