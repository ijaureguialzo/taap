# Tasks

## 1. Data model and validation

- [x] 1.1 `agents.allowed_sites` (JSON, default `[]`): migración + cast `'array'` en `Agent` + null → `[]` fallback — verificar `php artisan migrate` aplica sin errores y `Agent::first()` devuelve `allowed_sites` como array
- [x] 1.2 Helper único de validación/normalización (`AllowedSites`): minúsculas, trim, dedupe, tope 50, patrón de hostname RFC-ish sin esquema/puerto/ruta/userinfo, rechaza IP literal, `localhost`, hosts internos y `*` combinado — verificar tests unitarios cubren cada regla (válido, inválido esquema, inválido IP, `*` solo/combinado)

## 2. Egress (fragmento squid)

- [x] 2.1 `EgressSync` regenera el fragmento con ACLs/reglas por agente (`agent_<id>`, `agent_<id>_sites_*`), incluido `*` y skip de agentes sin IP; elimina la ACL `taap_internet` sin uso; orden determinista — verificar que el fragmento generado incluye reglas por agente y squid arranca con él (`squid -k reconfigure` sin errores)
- [x] 2.2 `EgressSync` purga reglas de agentes eliminados/desactivados y sigue sincronizándose desde provision/terminate/API — verificar test de sync con 2 agentes (uno con lista, uno `*`) que las reglas reflejan la lista
- [x] 2.3 Actualizar `squid.conf` (comentarios/TODO) y `docs/deployment.md` — verificar que los comentarios describen el modelo real (modelo global + sitios por agente + `*`)

## 3. Web: sección + guardado

- [x] 3.1 Nueva sección «Sitios permitidos» en la ficha del agente (sección de Configuración): textarea (uno por línea), nota de ayuda (`*` = cualquier sitio; Internet desactivado ⇒ lista ignorada), validación en guardado — verificar test Livewire: guardado con entradas válidas persiste; entradas inválidas rechazan con error claro
- [x] 3.2 Guardado persiste `allowed_sites` y llama a `EgressSync::sync()` (sin recrear contenedor); el toggle de Internet NO recrea ya el contenedor (web y API) — verificar que el guardado de la ficha no llama a provision y que `squid -k reconfigure` se emite
- [x] 3.3 Auditoría `agent.sites.changed` para admins (anterior/nuevo, misma transacción que el cambio) — verificar test de auditoría con admin y con usuario no-admin

## 4. API v1

- [x] 4.1 Payload de `allowed_sites` en index/show + validación en store/update (misma regla que la web) — verificar test API: payload incluye `allowed_sites`; update con listas válidas 200, inválidas 422 y mensaje claro
- [x] 4.2 `update` llama a `EgressSync` al guardar sitios/toggle (sin reprovision) — verificar que el toggle ya no recrea el contenedor en la API
- [x] 4.3 Auditoría igual que web (`agent.sites.changed` en la transacción de update para admins) — verificar test de auditoría vía API

## 5. iOS (paridad)

- [x] 5.1 DTOs + `ApiClient`: `allowed_sites` en DTO de agente y en payload de update — verificar tests unitarios de encode/decode con `allowed_sites`
- [x] 5.2 `AgentSettingsSheet`: campo de sitios permitidos (uno por línea) + validación visible — verificar build de la app y tests unitarios Swift (mismo mensaje de validación que la web)

## 6. Documentación y verificación final

- [ ] 6.1 `docs/deployment.md`: nota de «Internet por agente» y troubleshooting actualizados a la nueva semántica (allowlist por agente, `*`, toggle gate) — verificar las notas citadas en la doc existen y son coherentes con el código
- [ ] 6.2 Suite completa `php artisan test` + iOS unit tests + `php artisan route:list` — verificar todos los tests existentes y nuevos pasan

## Workflow follow-up

- Abrir el cambio y hacer `openspec validate per-agent-egress-allowlist` antes de archivar.
- Después de la implementación, archivar el cambio siguiendo el workflow del proyecto.
