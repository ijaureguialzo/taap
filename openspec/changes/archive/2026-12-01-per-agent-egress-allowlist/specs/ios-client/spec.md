# Spec Delta

## MODIFIED Requirements

### Requirement: Agent configuration
La aplicación SHALL permitir configurar por agente el modelo, los servidores MCP, el acceso a Internet, la lista de sitios permitidos y los límites de recursos, con las mismas reglas de validación que la web: el selector de modelos ofrecerá únicamente los modelos compatibles con el runtime del agente, marcará los modelos de proveedores no sanos sin bloquearlos, y el guardado se validará con las mismas reglas que la web (el servidor las aplica en todo caso).

#### Scenario: Change model from phone
- **WHEN** un usuario cambia el modelo de un agente desde la aplicación
- **THEN** el cambio se aplica con el mismo efecto que desde la web

#### Scenario: Selector filtrado por el formato del agente
- **WHEN** un usuario abre la configuración de un agente cuyo runtime consume solo un formato y existen proveedores en varios formatos
- **THEN** el selector ofrece únicamente los modelos de los proveedores de ese formato

#### Scenario: Marca de proveedor no sano
- **WHEN** el proveedor de un modelo del selector está marcado como no sano
- **THEN** la aplicación lo muestra atenuado con la etiqueta «no sano», sin bloquear la selección

#### Scenario: Sites from phone
- **WHEN** un usuario define la lista de sitios permitidos de un agente desde la aplicación
- **THEN** el cambio se aplica con el mismo efecto que desde la web
