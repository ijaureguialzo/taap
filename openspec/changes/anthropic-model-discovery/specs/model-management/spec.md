# Spec Delta

## MODIFIED Requirements

### Requirement: Model list discovery
Para todo proveedor, cualquiera que sea el formato de su API (compatible con OpenAI o con Anthropic), el sistema SHALL obtener la lista de modelos desde la ruta de modelos del endpoint cuando el admin lo guarda, permitiendo al admin editar manualmente la lista obtenida.

#### Scenario: Auto-discovery
- **WHEN** el admin guarda un proveedor OpenAI-compatible
- **THEN** los modelos disponibles se pueblan desde el endpoint y el admin puede añadir o quitar modelos de la lista

#### Scenario: Auto-discovery Anthropic
- **WHEN** el admin guarda un proveedor de formato Anthropic con endpoint y clave válidos
- **THEN** los modelos disponibles se pueblan desde la ruta de modelos del endpoint Anthropic y el admin puede añadir o quitar modelos de la lista

### Requirement: El sondeo de salud presenta la misma identidad que el proxy
La comprobación de salud de un proveedor SHALL usar la misma identidad
upstream que el proxy de modelos hacia ese proveedor, tanto en la
autenticación como en el `Host`: con un `base_url` en
`host.docker.internal`, el sondeo SHALL presentar como `Host`
`127.0.0.1[:puerto]` — la dirección por la que el gateway se ve a sí mismo,
igual que el proxy; y SHALL autenticar con el esquema del formato del
proveedor — `x-api-key` y `anthropic-version` para Anthropic,
`Authorization: Bearer` para el resto. Un gateway que sirva el tráfico de
agentes a través del proxy SHALL marcarse sano: el veredicto no depende
del alias de red del contenedor orquestador ni de una autenticación
distinta de la que el proxy usa.

#### Scenario: Gateway con restricción de Host
- **WHEN** un gateway OpenAI-compatible (p. ej. llama.cpp con
  `--allowed-host`) solo acepta `Host: 127.0.0.1` y su `base_url` está
  declarada con `host.docker.internal`
- **THEN** la comprobación de salud presenta `Host: 127.0.0.1:puerto`,
  recibe 200 y el catálogo muestra el proveedor como sano

#### Scenario: Sincronía probe/proxy
- **WHEN** el proxy de modelos enruta peticiones de un agente al upstream
  con éxito
- **THEN** la comprobación de salud del mismo proveedor devuelve el mismo
  veredicto que el tráfico real (no sano solo si el gateway también falló
  para el proxy)

#### Scenario: Endpoint Anthropic con clave válida
- **WHEN** se comprueba la salud de un proveedor de formato Anthropic con
  clave válida
- **THEN** el sondeo envía `x-api-key` y `anthropic-version` (no
  `Authorization: Bearer`), recibe 200 y el proveedor queda marcado sano
