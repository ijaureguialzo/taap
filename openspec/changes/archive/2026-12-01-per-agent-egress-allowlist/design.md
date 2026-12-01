# Design

## Context

Hoy todo agente va siempre por el proxy squid (`http_proxy` siempre seteado), pero `squid.conf` restringe a **todos** los agentes a hosts de modelo (la ACL `taap_internet` se genera y nunca se usa; `specFor` adjunta `taap-egress` siempre). El fragmento ACL lo regenera `EgressSync` (scheduler cada 5 min + provision/terminate + API update), y las reglas estáticas de acceso viven en `squid.conf`. Ver `proposal.md` para la motivación.

## Goals / Non-Goals

**Goals:**
- Allowlist de sitios por agente (hostnames), editable en web/iOS/API; persistida por agente y validada en servidor.
- `internet_enabled` como puerta maestra: apagado ⇒ la lista se ignora; encendido ⇒ lista vacía ⇒ nada externo, `*` como única entrada ⇒ cualquier sitio, si no ⇒ solo los sitios listados.
- Reconfiguración del egress al guardar (`squid -k reconfigure`) sin recrear el contenedor.
- Auditoría `agent.sites.changed` para admins.

**Non-Goals:**
- Allowlist global de hosts externos (hay una por agente; los hosts de modelo siguen global).
- Hosts con esquema/puerto/ruta, wildcards de subdominios separados, o per-site port ranges.
- Galería de "sitios recomendados" o plantillas de `allowed_sites` (decisión: fuera de alcance por ahora).
- Quitar la red `taap-egress` a los agentes sin Internet: `specFor` sigue anclando ambas redes (sin ella, `host.docker.internal`/MCP HTTP no funcionan en local).

## Decisions

### D1. Almacenamiento en JSON en la fila `agents`
Columna `allowed_sites` (JSON, default `[]`) + cast `'array'` en el modelo. Decisión: columna JSON — lista pequeña y uniforme por agente (sin nueva relación, sin join en la lectura de details). Alternativas descartadas: tabla `agent_allowed_sites` (más consulta, pero complejidad de sync para una lista acotada); usar `config` (JSON ya existente) pero escondido: mezcla datos operativos (config de runtime) con configuración de redes/seguridad.

### D2. Semántica del toggle y del wildcard
- Toggle apagado ⇒ la lista se ignora (el agente alcanza solo hosts de modelo). La lista se conserva en BD por si se reactiva Internet.
- Toggle encendido + lista vacía ⇒ nada externo.
- `*` como **única** entrada ⇒ cualquier sitio. `*` combinado con otros hosts ⇒ inválido.
- Hosts de modelo siempre permitidos (reglas estáticas actuales de `squid.conf`, inalteradas).
  Decisión: el wildcard literal `*` en vez de "usar el toggle como escape hatch" porque la spec actual lo hace engañoso y no es verificable en squid. Alternativa descartada: toggle=“cualquier sitio” (vuelve a ser el posture actual, engañoso); allowlist independiente del toggle (la UI propondría cambiar la puerta maestra sin entender el efecto).

### D3. Reglas por agente en el fragmento (squid.conf intacto)
`EgressSync` genera por agente-con-IP: ACLs `agent_<id> src <ip>` y `agent_<id>_sites_url/dns`, más reglas `http_access allow agent_<id> ...` en el fragmento. Las reglas estáticas de `squid.conf` siguen cubriendo localhost, `deny !taap_agents`, hosts de modelo y `deny all` (fallback). El fragmento se incluye al principio de `squid.conf`, así que sus reglas tienen prioridad.
  Para `*`: `http_access allow agent_<id>` (cualquier dst). `taap_internet` se elimina (no se usa).
  Decisión: dejar las reglas estáticas como están (menos riesgo que reescribir `squid.conf` por completo); el fragmento lleva las reglas por agente. Orden determinista (agentes por id, sitios ordenados) para diffs estables.

### D4. Validación servidor-side
Un helper único (`AllowedSites::normalize/valid`) usado por web, API e iOS:
- Minúsculas; trim; dedupe; tope (50).
- Solo hostname: patrón RFC-ish (`[a-z0-9-]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9-]+)*`), sin esquema/puerto/ruta/userinfo.
- Rechazar IP literal (v4/v6), `localhost` y hostnames internos (`taap-*`, `host.docker.internal`); modelo sigue disponible por separado.
- `*` solo como entrada única.

### D5. Web: sección y save flow
Nueva sección «Sitios permitidos» en la ficha (tarjeta junto a la de configuración): textarea con uno por línea + nota de ayuda. Guardar persiste + `EgressSync::sync()`. El cambio del toggle de Internet **ya no recrea el contenedor** (ni web ni API; la red es la misma y sólo cambia la regla en squid — la spec de recreación queda obsoleta). Se conserva el audit `agent.destroyed` y se añade `agent.sites.changed` para admins (actor, acción, objetivo agent, metadata {anterior, nuevo}) en la misma transacción.

### D6. iOS paridad
`AgentSettingsSheet` gana el mismo campo (texto multi-línea, uno por línea) con el mismo mensaje de validación; `Dtos` y `ApiClient` añaden `allowed_sites`. Paridad con web según `ios-client`.

## Risks / Trade-offs

- [Hostname que resuelve a una IP interna] → No se previene (`dstdomain`/`url_regex` matchea el hostname pre-resolución); mismo límite que los hosts de modelo hoy. Aceptado y documentado.
- [Reconfiguración squid falla (egress fuera)] → `EgressSync` lo loguea y sigue (igual que hoy). Los agentes entonces no aplican la nueva lista hasta la próxima sync (cada 5 min).
- [Número enorme de reglas en squid] → Pequeño en la práctica (cuotas por usuario, `taap_agents` ~decenas); `squid -k reconfigure` sobre config pequeña es barato.
- [Allowlist ignorada por toggle apagado] → UI debe mostrar la nota («Internet desactivado: la lista se ignora») para evitar confusionismo.
- [iOS parity × web] → validación de servidor aplicada en todo caso (web + API).
- [Elimina la recreación en toggle] → comportamiento más rápido y correcto, pero usuarios que dependían del restart del agente tras cambiar Internet deben esperar a un reinicio explícito (no necesario: el toggle sólo cambia reglas del proxy).

## Migration Plan

- Migración añade `agents.allowed_sites` (JSON, default `[]`): backfill vacío = «solo hosts de modelo» (posture actual) — sin ruptura.
- Deploy: `php artisan migrate --force` + re-arranque de orquestador/cola. Sin recrear contenedores de agente.
- Rollback: la columna se ignora en el código anterior; revertir migration.
