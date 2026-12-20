# Despliegue de TAAP (v1.0)

Guía de instalación y operación de la pila completa en un host con Docker.

## Qué hay

| Pieza | Qué es |
|---|---|
| `deploy/compose.yaml` | La pila: orquestador, cola, Postgres 16, egress (squid) |
| `deploy/entrypoint.sh` | Arranca en el orquestador: Reverb (WSS), scheduler, `taap:bridge`, servidor HTTP |
| `agents/pi`, `agents/hermes`, `agents/claude`, `agents/codex`, `agents/opencode` | Imágenes de los runtimes de agente |
| `deploy/squid` | Configuración + entrada del proxy de egress |
| `orchestrator` | Laravel 13 (web Livewire + API + Model Proxy + puente MCP) |
| `mobile/ios` | App iOS (XcodeGen; `make` en su directorio) |

## Prerrequisitos del host

- **Docker Engine** con el daemon accesible (el orquestador gestiona agentes a
  través del socket; se monta `docker.sock` en el contenedor orquestador).
- **Puertos libres** en el host: `80`/`443` (Traefik; siempre en la pila),
  `8011` (web/API; configurable con
  `TAAP_PORT`) y `8081` (WSS de Reverb; `TAAP_WS_PORT`, solo acceso directo).
- **~8 GB de RAM** libres para los contenedores (Postgres + orquestador +
  agentes) y **~10 GB de disco** (imágenes + datos de agentes).
- Dos directorios de datos (se crean solos, pero conviene preverlos):
  - `/var/lib/taap/squid` — fragmento ACL que escribe el orquestador
  - `/var/lib/taap/agents` — áreas persistentes de cada agente (sesiones,
    workspace, config); sobrevive a `docker compose down`
  - `/var/lib/taap/fs` — árbol del FS compartido (ver «FS compartido»);
    sobrevive a `docker compose down`
  - `/var/lib/taap/kb` — archivos originales de las bases de conocimiento
    (se documenta abajo); sobrevive a `docker compose down`
- Para modelos que corren **en el propio host** (router local, etc.): nada
  especial — los agentes y el orquestador lo alcanzan vía
  `host.docker.internal`.

## Instalación

```sh
git clone <repo> && cd taap
make env          # crea deploy/.env a partir de env.example
```

Edita `deploy/.env`:

| Variable | Qué poner |
|---|---|
| `APP_KEY` | `base64:…` de 32 bytes (`php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"`) |
| `DB_PASSWORD` | cualquier string seguro |
| `REVERB_APP_KEY` / `REVERB_APP_SECRET` | 20 caracteres aleatorios (base64 si quieres) |
| `TAAP_PORT` / `TAAP_WS_PORT` | puertos públicos (defecto 8011/8081) |
| `TAAP_PI_IMAGE` / `TAAP_HERMES_IMAGE` / `TAAP_CLAUDE_IMAGE` / `TAAP_CODEX_IMAGE` / `TAAP_OPENCODE_IMAGE` | nombres de las imágenes de agente (defecto `taap/*:local`) |

### Versiones de imágenes de contenedores

Todo lo que pinta en `deploy/.env` que tenga el prefijo `TAAP_` con su
sufijo `_VERSION` (o `TAAP_HERMES_BASE_IMAGE`) gobierna las versiones de
las imágenes de la pila. Son 12 variables agrupadas en una sección única de
la plantilla (`deploy/env.example`, copia local en `deploy/.env`), cada una
con su comentario:

| Variable | Defecto | Consumo |
|---|---|---|
| `TAAP_POSTGRES_VERSION` | `16` | `pgvector/pgvector:pg<N>` (compose) |
| `TAAP_TRAEFIK_VERSION` | `3` | `traefik:<N>` (compose) |
| `TAAP_ALPINE_VERSION` | `3.20` | `FROM alpine:<N>` (egress) |
| `TAAP_COMPOSER_VERSION` | `2` | `FROM composer:<N>` (orquestador, stage vendor) |
| `TAAP_NODE_VERSION` | `24` | `FROM node:<N>` (orquestador, stage frontend) y `node:<N>-bookworm` (agentes) |
| `TAAP_PHP_VERSION` | `8.4` | `FROM php:<N>` (orquestador, stage runtime) |
| `TAAP_PI_VERSION` | `1.6.0` | `@earendil-works/pi-coding-agent@<N>` |
| `TAAP_HERMES_BASE_IMAGE` | `nousresearch/hermes-agent:stable` | `FROM <imagen>` (hermes) |
| `TAAP_CLAUDE_CODE_VERSION` | `2.1.329` | `@anthropic-ai/claude-code@<N>` |
| `TAAP_AGENT_SDK_VERSION` | `0.3.329` | `@anthropic-ai/claude-agent-sdk@<N>` |
| `TAAP_CODEX_VERSION` | `0.171.0` | asset de `codex-app-server` (`rust-v<N>`) |
| `TAAP_OPENCODE_VERSION` | `1.19.6` | `opencode-ai@<N>` |

Los defaults coinciden con los ARGs de los Dockerfiles y los defaults de
los YAML de compose, así que `make build`/`make images` sin ninguna
variante en `.env` construye exactamente los valores actuales (CI incluido).
Para actualizar una versión, edita la variable en `deploy/.env` (no en el
repo), reconstruye con `make build` y `make images`, y reinicia la pila:

```sh
make build && make images
make up
```

(`make up` recrea los contenedores afectados; las sesiones de los agentes se
reanudan sola vía el puente.)

```sh
make build        # orquestador + egress
make images       # agentes Pi, Hermes, Claude, Codex y OpenCode (taap/agent-{pi,hermes,claude,codex,opencode}:local)
make up           # crea taap-internal/taap-egress si no existen y arranca la pila
make seed         # (solo la primera vez) admin + proveedor/modelo de ejemplo
```

`make up` depende de `make networks`, que crea las dos redes **externas**
`taap-internal` (`--internal`, 10.163.3.0/24) y `taap-egress` (NAT, 10.163.4.0/24)
si faltan. Son externas a propósito (los agentes se crean vía Docker API y deben
sobrevivir a `docker compose down`); `make down`/`make clean` no las destruyen.
Si ya existen (p. ej. de una instalacion anterior) se dejan como estan.

`make seed` crea:

- **Usuario `admin@taap.local`** (contraseña `taap1234` — cámbiala en el
  primer login desde la web) con rol admin.
- Proveedor `openai` (`https://api.openai.com/v1`, sin clave) y
  `qwen-local` (`http://host.docker.internal:8000/v1`).
- Modelos `gpt-5.2`, `gpt-5.2-mini` y `Qwen3.8-27B` (el del router local).

Comprueba:

```sh
make ps           # todos healthy/running
curl -s localhost:8011/up   # 200
```

Abre `https://taap.test` (o `http://localhost:8011`), entra con el admin y ve
el dashboard.

## Webhook de fallo de agente

Cuando un agente transiciona a «error», el orquestador envía un POST
JSON al webhook configurado (admin) con el payload
`{ event: 'agent.failed', agent_id, name, runtime, status_from, status_to, cause, at, url }`.

- Configuración (admin, API v1 — `failure_webhook_url` / `failure_webhook_secret`
  en `PUT /api/v1/settings`; el secret se cifra en reposo y nunca se devuelve
  ni se audita): URL y secreto HMAC compartido.
- La firma se viaja en la cabecera `X-TaaP-Signature: sha256=<hmac(secret, body)>`
  junto a `X-TaaP-Event`. El receptor debe verificar la firma antes de procesar.
- Reintentos: hasta 3 intentos (10/30/60 s) en errores 5xx/timeout; los 4xx no
  reintentan (URL rota). El último intento (resultado + http_code) aparece en el
  panel `/health`.
- La notificación es best-effort: nunca bloquea la transición del agente ni
  el chat.

## Visor de logs del agente

Vista read-only del tail de logs del contenedor del agente (owner/admin),
en la ficha del agente (web y iOS). Selector de tamaño (50/200/500 líneas),
copia al portapapeles, status claro para `no-container` y `unavailable`.
API: `GET /api/v1/agents/{id}/logs?tail={50|200|500}` → `{status, lines}`.
Solo tail: sin retención de logs (el daemon docker es el único origen).

## Búsqueda y exportación del chat

El chat es buscable y exportable (por agente, owner/admin):

- **Búsqueda** — barrita de búsqueda en el chat (web): la consulta se ejecuta
  al cambiar (~250ms) y muestra los mensajes que contienen el término,
  ordenados por relevancia. API: `GET /api/v1/agents/{id}/messages/search?q=&page=`.
- **Exportación** — `GET /api/v1/agents/{id}/messages/export?format=md|json`
  devuelve el historial completo (markdown o JSON) como adjunto.

En Postgres la búsqueda usa `tsvector` + `ts_rank` (índice GIN en la columna
generada `body_tsvector`); en sqlite usa LIKE (misma escala de datos, mismo
contrato). En la app iOS, el filtro es local (la sesión ya trae el historial)
y la exportación se comparte vía share sheet.

## Grafo de agentes

Pestaña «Grafo» en la barra de navegación (`/graph`, ruta `graph.index`): un
lienzo global (Vue Flow) con los agentes visibles del usuario — propios o
todos para el admin — y sus recursos (bases de conocimiento, servidores MCP
y carpetas FS montadas), con aristas por tipo de conexión. El badge de
estatus de cada agente se actualiza en vivo por Reverb. Se puede arrastrar
los nodos (la posición se guarda con debounce en `graph_layouts` y se
restablece con el control «Restablecer»), crear/eliminar conexiones desde el
lienzo o el panel lateral (comunicación, KB, MCP, FS; KB/MCP reinician el
agente y auditan igual que el ajustes del agente, FS reinicia el agente),
y filtrar/buscar nodos por tipo. Las posiciones persistidas se respetan al
navegar y no se pierden al filtrar.

## Plantillas de agente

Cada usuario puede crear plantillas de agente — nombre, runtime, modelo
sugerido, servidores MCP precargados, Internet y límites — y usarlas como
punto de partida en la creación (web y iOS). La plantilla se aplica
pre-llenando runtime, modelo e Internet; el usuario puede modificarlos
libremente antes de crear. Las reglas son: runtime en el registro, modelo
compatible con el runtime, y nombre único por usuario.

- Web: página de creación — picker «Plantilla» + botón «Usar plantilla».
- API v1: `GET/POST/PUT/DELETE /api/v1/templates` (owner-only; el admin puede
  listar las de cualquiera con `?all=true`, pero no editarlas).

## Salud del sistema

Panel de salud operativo (rol admin): `/health` — agentes por estado en
vivo (refresh cada 10 s), últimos fallos (agent_events `type=error`) y
salud de proveedores (estado + última comprobación, si no se ha comprobado,
se muestra «sin comprobar»). API: `GET /api/v1/health/summary` (admin) con
el mismo shape (`agents_by_status`, `recent_failures`, `providers`).

## Backup y restore

`taap:backup` produce un bundle fechado (`<TAAP_BACKUP_DIR>/<timestamp>/`)
con `db.sql.gz` (dump de Postgres vía docker compose, o copia de sqlite),
`fs-root.tar.gz` (raíz de `TAAP_FS_HOST_BASE`), `agent-data.tar.gz`
(`TAAP_AGENT_DATA_HOST`), `kb-originals.tar.gz` (archivos originales de
bases de conocimiento, raíz de `TAAP_KB_HOST_BASE`) y `manifest.json` con
sha256 y tamaño por parte.
Para volver a restaurar:

```sh
php artisan taap:backup:restore <bundle> --yes
```

La restauración **borra y sobrescribe** los datos existentes en el destino.
Antes de cualquier escritura, verifica los hashes del manifiesto y aborta en
cualquier fallo de integridad. El bundle **excluye secretos** (`.env`, claves
de proveedores, tokens): reponerlos es manual tras la restauración
(recrear `.env`, volver a crear proveedores si hace falta). Regla de
ventana: detener orquestador y cola durante el restore; las sesiones de
agentes se reanudan al arrancar de nuevo.

## Uso de modelos

El proxy de modelos escribe una entrada de telemetría por petición
(`model_usage`: agente, proveedor, modelo, tokens entrada/salida, estado y
latencia) de forma best-effort — si la escritura falla, la respuesta se
sirve igual. No hay retención automática en esta versión.

- Web: `/usage` (rol admin) — agregados (requests, tokens, errores) por
  agente y lista paginada de peticiones.
- API: `GET /api/v1/usage?agent_id=&provider_id=&from=&to=&page=` (admin):
  filas paginadas + `totals`, `per_agent` y `per_provider`.

## Auditoría

El panel de administración registra de forma inmutable cada acción admin
(alta/edición/borrado de usuarios, proveedores, modelos, MCP, toggle de
registro y borrado de agentes) en la tabla `audit_log`. La entrada se escribe
en la misma transacción que la operación: si la escritura falla, la operación
no se aplica.

- Web: `/audit` (rol admin) — filtros por actor, acción, objetivo y rango de
  fechas, con paginación.
- API: `GET /api/v1/audit?action=&target_type=&actor_id=&from=&to=&page=`
  (admin).

La tabla de auditoría es de solo lectura desde la app. La retención de datos
(borrado de entradas) queda deliberadamente fuera del alcance de esta versión.

## Autenticación en dos pasos (2FA) y passkeys

Todas las cuentas locales pueden habilitar 2FA (TOTP) y/o registrar passkeys
(WebAuthn) desde el perfil. La autenticación es **opt-in**: un usuario sin
2FA entra con su contraseña como antes.

- Web: perfil → «Autenticación en dos pasos». Escanea el QR, confirma el
  código de 6 dígitos y guarda los códigos de recuperación (se muestran una
  sola vez). Passkeys se registran desde el mismo perfil (requiere un
  navegador con WebAuthn).
- iOS: al iniciar sesión, si el servidor responde `requires_two_factor`, la app
  muestra el reto con el código (o un código de recuperación). Login por
  passkey en iOS nativo no está incluido (los passkeys funcionan sobre Web).
- Sesiones sin 2FA habilitado siguen funcionando sin cambios.

El 2FA no es obligatorio por rol en esta versión (los admins pueden optarse
por sí mismos). Para forzarlo, habrá una futura fase que lo exigirá.

## Endpoints públicos (FQDN y websocket)

La pila expone dos hosts por Traefik (FQDN configurables en `deploy/.env`):

| Variable | Para qué | Defecto |
|---|---|---|
| `FQDN_TAAP` | Frontend + API del orquestador (router `lamb`, :8000 interno) | `taap.test` |
| `FQDN_WS` | Servidor de eventos Reverb (router `ws`, :8080 interno, TLS :443) | `ws.taap.test` |

Los clientes (web e iOS) no configuran el websocket a mano: el orquestador
se lo comunica con el endpoint público (`TAAP_PUBLIC_HOST`,
`TAAP_PUBLIC_SCHEME`, `TAAP_REVERB_PUBLIC_PORT`; la web lo inyecta en el
layout y la app lo pide a `GET /api/v1/reverb-config`). Con los defectos,
ambos conectan a `wss://ws.taap.test` (443) a través de Traefik; el
navegador bloquearía un `ws://` directo desde la página HTTPS.

Lo mismo aplica a la propia app web (router de `FQDN_TAAP`): la página se
sirve por https, pero `APP_URL` es la URL interna (http) que usan los
agentes. `TAAP_FORCE_HTTPS=true` (fijada en `deploy/env.example`) fuerza
el esquema de las URLs que la aplicación genera —assets de Vite, redirects,
`url()`/`asset()`—, y así el CSS/JS cargan sin contenido mixto. Tri-estado:
`true` → https; `false` → http; sin definir → derivado del esquema de
`APP_URL` (el estado de siempre; no afecta el dev local en http).

**Desplegar en otro dominio** (p. ej. producción en `itlent.eus`): sin
tocar código, en el `.env` del host,

```
FQDN_TAAP=taap.itlent.eus
FQDN_WS=ws.taap.itlent.eus
TAAP_PUBLIC_HOST=ws.taap.itlent.eus
```

(esquema `https` y puerto `443` se mantienen) y regenera el certificado
para los dos dominios:

```sh
make certs DOMAINS="taap.itlent.eus ws.taap.itlent.eus"
make build && make up
```

**Solo LAN / sin Traefik** (p. ej. la app iOS apuntando a la IP del host):
`TAAP_PUBLIC_HOST=<IP del host>`, `TAAP_PUBLIC_SCHEME=http`,
`TAAP_REVERB_PUBLIC_PORT=<TAAP_WS_PORT>` y `TAAP_FORCE_HTTPS=false` (o sin
definir).

## Primer modelo (endpoint propio)

1. **Proveedores** → Nuevo: nombre, tipo (`openai`/`anthropic`/`other`),
   URL base (`https://api.openai.com/v1`, tu router, …) y API key.
   La key solo se escribe; las vistas la enmascaran y el Model Proxy la
   inyecta en cada llamada (los agentes nunca la ven).
2. **Modelos** → Nuevo: el proveedor, el `model_id` exacto que espera el
   endpoint (`gpt-5.2`, `orcarouter/Qwen3.8-27B-Uncensored-MLX`, …),
   ventana de contexto y tokens máximos.

El Model Proxy normaliza OpenAI y Anthropic tras el orquestador; los
agentes llaman a `http://taap-orchestrator:8000/…` con su token de agente.
Si el endpoint corre en el host (router local), usa como URL base
`http://host.docker.internal:<puerto>/v1`.

## Primer agente

1. **Agentes** → Nuevo: nombre, runtime (`pi`, `hermes`, `claude`, `codex` o `opencode`), modelo y, si
   quieres, prompt de sistema. El nombre es un identificador de visualización libre:
   dos agentes pueden compartirlo (incluso de usuarios distintos); cada agente recibe
   un **slug único global** estable (`pi`, `pi-2`, …) que aparece en los payloads de la
   API (`slug` de `GET /agents`) y no cambia al renombrar.
2. El orquestador crea su contenedor (red `taap-internal`, sin salida
   directa a Internet; todo el tráfico sale por el proxy squid), le monta
   `/workspace` + datos persistentes y le asigna un token.
3. Enseguida aparece como `starting` → `idle`; chatea desde la web o la app
   iOS. Cada agente tiene cuota por usuario (la del admin por defecto es 3;
   se ajusta en **Usuarios**).

Notas de operación:

- **Internet por agente**: el interruptor de Internet actúa como puerta
  maestra del egress por proxy squid. Con Internet **apagado**, el agente
  solo alcanza hosts de modelo, aunque tenga sitios en su lista. Con
  Internet **encendido**, el agente puede alcanzar hosts de modelo + los
  sitios de su lista (hostnames), o cualquier sitio si la lista contiene
  `*` como única entrada. Los sitios se editan en la ficha del agente
  (Configuración → «Sitios permitidos»), la API (`allowed_sites`) o la app
  iOS, y el orquestador reescribe el fragmento ACL y ejecuta
  `squid -k reconfigure` al guardar.
- **Aislamiento completo de red**: los agentes nunca disponen de ruta NAT —
  solo la red interna `taap-internal` (sin default route) — y todos los
  flujos a Internet pasan por el proxy squid. El flag `host.docker.internal`
  es un opt-in de desarrollo local (`TAAP_HOST_GATEWAY=true`); en
  producción queda desactivado y todo externo pasa por squid.
- **Bot-detection**: cuando un sitio rechaza la conexión porque detecta un
  cliente automático (challenge de Cloudflare y similares), la extensión
  `taap-web-guard` sustituye el HTML bruto por un mensaje claro: el sitio
  rechazó la petición por reconocerlo como bot. Esto es **esperable**: la
  página no se leerá desde el agente. elpais.com es el caso canónico —
  su anti-bot contesta 403 con un challenge de JavaScript a todo cliente
  automático (incluidos los que respetan la allowlist). Es una limitación
  del modelo (páginas con anti-bot), no del cableado: otros sitios (p. ej.
  elmundo.es, rtve.es) responden normalmente.
- **Aprobaciones**: Pi no tiene sistema nativo de aprobaciones (`pi --mode
  rpc` no pregunta antes de ningún tool call) — TAAP no le impone ningún
  gate: los comandos `bash`, las escrituras y las lecturas corren directo.
  El aislamiento es el contenedor propio + los binds ro/rw del FS
  compartido + la red egress (squid). Los demás runtimes usan su sistema
  nativo de aprobaciones (config por TAAP): se responden desde la web o la
  app (y por API: `POST /api/v1/agents/{id}/approvals/{id}` con
  `note=once|always|deny`), con timeout por agente
  (`approval_timeout_seconds` en la config del agente) que auto-resuelve
  la aprobación pendiente como deny al expirar. Hermes renderiza
  explícitamente `approvals: mode: smart` (con `timeout: 300` y
  `cron_mode: deny`) en su `config.yaml` — el valor efectivo del default
  del gateway, declarado para que una actualización de imagen no lo cambie
  en silencio.
- **«Permitir siempre» = comando exacto** (exact-command-approval-grants):
  al elegir «permitir siempre» para un comando, el orquestador persiste
  el grant como la invocación exacta normalizada (herramienta + input; los
  espacios internos se colapsan, así que «git  status» y «git status» son
  el mismo grant). El grant se guarda por agente en la BD
  (`agent_approval_grants`) y se refleja en `/data/approvals.json` del
  volumen del agente (regenerado en cada grant/revocación, lectura
  fail-closed en cada `canUseTool`): sin el fichero o con un formato
  inválido no hay auto-aprobación. La lista y la revocación viven en la
  ficha del agente (columna lateral) y en la API v1
  (`GET`/`DELETE /api/v1/agents/{id}/approval-grants`, selector/comparador
  por agente). Cada grant lleva auditoría `agent.approval.granted` /
  `agent.approval.revoked`.
- **Cambio de semántica tool-level → comando exacto**: los grants
  tool-level de siempre (el set `always_allowed` del sidecar y del fichero
  de estado) se han eliminado. Tras esta migración los grants antiguos no
  existen: el usuario re-otorga el comando exacto que necesite una sola
  vez y la revocación funciona igual que antes. No hay migración de
  datos de grants (se descartan deliberadamente).
- **Parar/borrar** un agente desde la web detiene y elimina su contenedor;
  los datos (sesiones Pi, workspace) persisten en `/var/lib/taap/agents`.
  Para operar a todos a la vez con una sola acción, ver
  [«Operaciones Docker de la flota de agentes»](#operaciones-docker-de-la-flota-de-agentes).

## Límites de recursos por agente

Cada agente puede llevar límites de **CPU** (decimal, 0–32) y **memoria**
(formato Docker: `512m`, `1g`, `1024k`, …). Ambos son opcionales:
**null = sin límite**.

- **Web**: la vista avanzada de configuración (Agentes → ficha → «Configuración
  avanzada») tiene las entradas CPU/Memoria junto al reinicio automático;
  guardar con cambios recrea el contenedor (la sesión se conserva en el volumen).
- **API v1**: `cpu`/`memory` en `POST /api/v1/agents` y `PUT
  /api/v1/agents/{id}` (`cpu`: numeric 0–32; `memory`: regex de formato Docker).
  El payload del agente (index/show/update/store) los incluye.
- **App iOS**: la hoja de ajustes tiene las mismas entradas (mismas reglas de
  validación) y la ficha lo muestra.
- **Plantillas**: la creación pre-rellena CPU y Memoria desde la plantilla
  (modificable antes de crear) y el agente se crea con esos valores.

Al cambiar los límites, el orquestador los aplica **recreando el contenedor**
(`docker create --cpus/--memory`), vía `needsMountRecreate()`: el reinicio
(fila o masivo) no requiere cuota (igual que la parada); solo los arranques
la exigen.

## Operaciones Docker de la flota de agentes

Los contenedores de agentes nacen con la etiqueta compose
`com.docker.compose.project=taap-agents` (junto a las `taap.*` operativas),
de modo que en Docker Desktop aparecen agrupados en la carpeta propia
`taap-agents`, separados de la clave `taap` de los contenedores del
orquestador, la BD, etc. Para operarlos a todos a la vez:

```sh
make agents-start    # arranca todos los contenedores de agentes etiquetados
make agents-stop     # detiene todos los contenedores de agentes etiquetados
make agents-delete   # elimina los contenedores de agentes etiquetados (los datos persisten)
```

Las operaciones son a nivel contenedor (docker): el puente, al arrancar la
pila o en su ciclo de ~60 s, re-arranca los agentes que deberían estar vivos
(`auto_restart=true`), así que parar/borrar no es permanente; los agentes
detenidos desde la web (estado «stopped») no se recrean. Los contenedores
legacy (sin la etiqueta compose, p. ej. los existentes antes de esta
versión) no se ven afectados: si los eliminas, hazlo a mano (`docker rm -f
<contenedor>`) — el operador es quien los limpia.

`make down` para y elimina la pila **y** elimina los contenedores de agentes
etiquetados; los volúmenes (`taap_pgdata`) y los binds de datos del host
(`$TAAP_AGENT_DATA_DIR`, `$TAAP_FS_ROOT`, `$TAAP_SQUID_DIR`) permanecen.

`make clean` elimina todo: contenedores de la pila y de agentes, el volumen
de Postgres y las rutas de datos del host (`$TAAP_SQUID_DIR`,
`$TAAP_AGENT_DATA_DIR`, `$TAAP_FS_ROOT`, leídas de `deploy/.env` con fallback
a `/var/lib/taap/*`). Antes de actuar lista lo que se va a borrar y pide
confirmación; si la rechazas, no elimina nada.

## FS compartido

Un único árbol físico en el host (`TAAP_FS_ROOT`, defecto
`/var/lib/taap/fs`) que los usuarios suben/bajan desde la web («Archivos») y
que los agentes pueden montar carpeta a carpeta.

- **Una raíz física, vistas virtuales**: dentro del orquestador y de la cola
  el árbol vive en `/data/fs` (bind; `TAAP_FS_BASE`); cada contenedor de
  agente lo ve en `/fs` como **arena en solo lectura** + los binds de las
  carpetas que tenga configuradas (`read_write` = rw, `read_only` = `:ro`,
  `disabled` = sin montaje). El kernel — no el prompt — aplica los modos.
- **Vistas por rol**: el admin ve el árbol completo; cada usuario ve su
  home (`/var/lib/taap/fs/<fs_slug>`, un slug corto único asignado en
  la migración/backfill) y no sale de ella; un path fuera de la home se
  marca «externa» en la web.
- **Carpetas por agente**: en la ficha del agente (sección «Carpetas
  compartidas») el propietario o el admin añaden carpetas con su modo.
  El agente las ve en el chat con la ruta `/fs<carpeta>`. La API v1
  también las expone/acepta en los agentes (`fs_mounts`).
- **Sin dialogs en Pi**: Pi ejecuta los comandos `bash` que tocan las
  carpetas montadas sin pedírselo (no tiene gate de aprobaciones); el
  modo ro lo aplica el kernel vía mounts `:ro`, no un diálogo — la
  escritura en una carpeta ro falla (EROFS) y el error se reporta en el
  chat. En los otros runtimes (Claude, Codex, OpenCode), los permisos se
  declaran en su config (p. ej. lectura permitida en `/fs/**` y ediciones
  solo en los paths read/write).

**Cambiar `TAAP_FS_ROOT`** (p. ej. moverlo a otro volumen/disco): el bind
viaja dentro de los contenedores, así que requiere:

```sh
# en deploy/.env: TAAP_FS_ROOT=/nuevo/ruta/fs
docker compose -f deploy/compose.yaml -f deploy/compose.traefik.yaml up -d --force-recreate orchestrator queue
```

y luego el **rollout a la flota de agentes** (recrea los contenedores con
los nuevos binds, reanudando las sesiones):

```sh
docker compose -f deploy/compose.yaml exec -T orchestrator php artisan taap:agents:reprovision --dry-run
docker compose -f deploy/compose.yaml exec -T orchestrator php artisan taap:agents:reprovision
```

Verifica después con `docker inspect <contenedor>` que cada agente lleva
`<TAAP_FS_ROOT><path>:/fs<path>` y que los agentes vuelven a `idle`.

**Actualizar** (pull + imágenes nuevas) no toca el FS: los agentes no se
recrean solos; el puente se re-adjunta y el esqueleto de la arena se
re-asegura. Solo un cambio de mounts (carpetas del agente, raíz) requiere
el `taap:agents:reprovision` o el **Reiniciar** de cada ficha (que aplica
el mismo flujo).

## Bases de conocimiento

Las bases de conocimiento (`knowledge-bases`) permiten a los agentes
consultar documentación de referencia de forma controlada: archivos se
convierten a texto (Markdown/PDF/DOCX/PPTX/XLSX/HTML/CSV/JSON/XML/EPUB/ZIP
vía MarkItDown; JPEG/PNG vía el modelo global de visión), se chunkean y se
embeben en pgvector (`knowledge_base_chunks`, índice HNSW de coseno) para
qúe los agentes consulten vía el servidor MCP `base_conocimiento`.

- **Web**: `/kb` (listado + alta) y `/kb/{kb}` (archivos con estado,
  reprocesado, shares, agentes conectados). La conexión de una KB a un
  agente se hace desde «Ajustes avanzados» del agente (sección Bases de
  conocimiento).
- **Ajustes del sistema** (admin): `knowledge.embedding_model` (solo
  proveedores OpenAI-compatible con capability `embedding`) y
  `knowledge.vision_model` (modelos con capability `vision`). Cambiar el
  modelo de embeddings re-embebe todas las KBs (job
  `KnowledgeReembed` en cola).
- **Archivos originales**: `/data/kb/<slug>/` (volumen `TAAP_KB_ROOT`,
  defecto `/var/lib/taap/kb`, montado en `/data/kb` en orquestador y cola).
- **Compartición**: owner/admin con control total; shares por usuario
  (`read` | `read_write`) + alcance "todos" (`share_level`).
- **Backup/restore**: el bundle incluye `kb-originals.tar.gz` (ver
  «Backup y restore»).

### API v1 de bases de conocimiento

Autenticación por token Sanctum (`Authorization: Bearer …`). Mismos
permisos que la web (404 si no hay acceso; 403 si falta permiso de
escritura; 422 en validación; 413 al superar el tope de subida).

| Recurso | Método | Descripción | Respuesta |
|---|---|---|---|
| `/api/v1/knowledge-bases` | GET | Listado de KBs del usuario | 200 `{knowledge_bases: [...]}` |
| `/api/v1/knowledge-bases` | POST | Alta (`{name, description?}`) | 201 `{knowledge_base: {...}}` |
| `/api/v1/knowledge-bases/{kb}` | GET | Detalle | 200 `{knowledge_base: {...}}` |
| `/api/v1/knowledge-bases/{kb}` | PUT | Edición (`{name, description?}`) | 200 `{knowledge_base: {...}}` |
| `/api/v1/knowledge-bases/{kb}` | DELETE | Borrado (owner/admin/read_write) | 200 `{ok: true}` |
| `/api/v1/knowledge-bases/{kb}/files` | GET | Listado de archivos | 200 `{files: [...]}` |
| `/api/v1/knowledge-bases/{kb}/files` | POST | Subida multipart (`file`) | 201 `{file: {...}}` (ingesta encolada) |
| `/api/v1/knowledge-bases/{kb}/files/{file}` | DELETE | Borrado de archivo | 200 `{ok: true}` |
| `/api/v1/knowledge-bases/{kb}/files/{file}/reprocess` | POST | Reprocesado (encola `KnowledgeIngest`) | 200 `{file: {...}}` |
| `/api/v1/knowledge-bases/{kb}/shares` | GET | Shares + alcance | 200 `{share_level, shares: [...]}` |
| `/api/v1/knowledge-bases/{kb}/shares` | POST | Añadir/actualizar share (`{user_id, level}`) | 201 `{share: {...}}` |
| `/api/v1/knowledge-bases/{kb}/shares/{share}` | DELETE | Quitar share | 200 `{ok: true}` |
| `/api/v1/knowledge-bases/{kb}/share-level` | PUT | Alcance "todos" (`{share_level: null|read|read_write}`) | 200 `{share_level}` |
| `/api/v1/knowledge-bases/{kb}/agents` | GET | Agentes conectados | 200 `{agents: [...]}` |
| `/api/v1/knowledge-bases/{kb}/agents` | POST | Conectar agente (`{agent_id}`) | 201 `{agent: {...}}` |
| `/api/v1/knowledge-bases/{kb}/agents/{agent}` | DELETE | Desconectar agente | 200 `{ok: true}` |

Respuesta de una KB (`knowledge_base`): `{id, name, slug, description,
owner_id, owner, share_level, files_count, shares_count, agents_count,
created_at}`. Respuesta de un archivo (`file`): `{id, knowledge_base_id,
original_name, mime, path, size_bytes, sha256, status (pending |
converting | ready | failed), error_message, created_at}`. Respuesta de un
share (`share`): `{id, user_id, user, level}`. Respuesta de un agente
(`agent`): `{id, agent_id, agent: {id, name} | null}`.

Los chunks de cada archivo y el índice HNSW no se exponen por la API (son
internos del pipeline de embeddings).

## App iOS

- Apertura: `mobile/ios/regenerate.sh` (XcodeGen) y abrir `Taap.xcodeproj`.
- En ajustes: base URL del orquestador (p. ej. `http://192.168.x.y:8011`),
  login y token. El canal WSS no se deriva del base URL: la app lo pide al
  orquestador (`GET /api/v1/reverb-config`) y conecta al endpoint público
  configurado (por defecto `wss://ws.taap.test`; ver «Endpoints públicos»).

## Verificación

```sh
make lint         # Pint + build de assets
cd orchestrator && php artisan test
cd orchestrator && vendor/bin/phpstan analyse --memory-limit=2G
./deploy/smoke-e2e.sh   # E2E: proveedor → agente Pi (aprobación + MCP) → Hermes → FS compartido (9.1)
./deploy/audit-agents.sh  # auditoría de endurecimiento de los contenedores
```

## Actualizar

```sh
git pull
make build && make images
docker compose -f deploy/compose.yaml -f deploy/compose.traefik.yaml up -d --force-recreate orchestrator queue
```

Si has editado `deploy/.env` (el `env_file` se carga en la creación del
contenedor) o `deploy/compose.traefik.yaml` (labels de Traefik), usa el mismo
`up` con ambos ficheros —o directamente `make up`— para que surta efecto.

Los agentes no necesitan recrearse (el puente `taap:bridge` se re-adjunta
solo); si cambias el modelo/MCP de uno, usa **Reiniciar** en su ficha.
Si cambias sus **carpetas del FS** (o la raíz `TAAP_FS_ROOT`), los binds
cambian: usa `php artisan taap:agents:reprovision` (ver «FS compartido»);
las sesiones se reanudan, no se pierden.

## Solución de problemas

| Síntoma | Causa probable |
|---|---|
| Agente `offline` tras `docker compose down/up` | Normal los primeros 30 s: el bridge re-adjunta solo. Si persiste, `make logs` |
| El modelo no responde desde un agente | Comprueba el endpoint: `curl <url>/models` desde el host; para routers locales, la URL debe ser `host.docker.internal` |
| Egress 403 para un host | El host no está en la allowlist de ese agente (solo hosts de modelos + los sitios de tu lista) |
| WSS no conecta (web o iOS) | Comprueba que el host resuelve `ws.taap.test` (o el `FQDN_WS` configurado), que el certificado lo cubre y que `TAAP_PUBLIC_HOST`/`TAAP_PUBLIC_SCHEME`/`TAAP_REVERB_PUBLIC_PORT` apuntan a donde debe; en solo LAN usa la IP + `http` + `TAAP_WS_PORT` (ver «Endpoints públicos») |
| CSS/JS no cargan (página en blanco, contenido mixto en la consola) | La página es https pero los assets salen http: `TAAP_FORCE_HTTPS=true` en `deploy/.env` y `make build && make up` (ver «Endpoints públicos»); si usas caché de config, regénerala (`php artisan config:cache`) |
| Aprobación nunca aparece | El modelo no invocó la herramienta (modelos pequeños dudan): reenvía el mensaje |

## Tests iOS (local)

La app iOS se construye con Xcode (deployment target iOS 26+) y los tests
unitarios de la capa Swift no requieren servicio ni red:

```sh
cd mobile/ios
./regenerate.sh                     # regenera Taap.xcodeproj desde project.yml
xcodebuild -project Taap.xcodeproj -scheme Taap \
  -destination 'platform=iOS Simulator,name=iPhone 17' \
  test -only-testing:TaapUnitTests
```

Los tests cubren: DTOs de mensajes/runtimes/modelos, DTO de 2FA (challenge
and challenge response), Filtros de chat (ApiClient), lógica de Reverb y
tema y componentes de DTO de modelos. Los tests de UI
(`TaapUITests`) no corren en CI (requieren simulador completo); se ejecutan
localmente desde Xcode bajo demanda.

La CI (`.github/workflows/ci.yml`, job `ios`) corre los mismos tests unitarios
en un runner macOS antes de que el cambio llegue a `main`.
