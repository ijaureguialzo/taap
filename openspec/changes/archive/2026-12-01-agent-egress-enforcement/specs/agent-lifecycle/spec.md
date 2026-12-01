# Spec Delta

## ADDED Requirements

### Requirement: Bot-detection feedback
Cuando un destino rechazó la conexión porque detecta un cliente automático (challenge de Cloudflare, página 403 de bot-detection o equivalente), el sistema SHALL informar al usuario de qué pasó — que la página rechazó la petición como bot y no se pudo leer el contenido — en lugar de mostrar el HTML bruto del challenge o un error genérico. El sistema SHALL conservar el detalle técnico para depuración, pero la respuesta observable del agente SHALL explicar la situación.

#### Scenario: Bot challenge surfaced to the agent
- **WHEN** el agente intenta leer una página que responde con un challenge de anti-bot
- **THEN** el agente reporta al usuario que el sitio rechazó la conexión por reconocerlo como bot, en vez de pegar el HTML del challenge

#### Scenario: Normal page unaffected
- **WHEN** el agente lee una página que responde normalmente
- **THEN** el contenido recibido se presenta al usuario sin transformación

## MODIFIED Requirements

### Requirement: Per-agent Internet access
El usuario SHALL poder activar o desactivar el acceso a Internet de cada agente. El agente SHALL estar confinado a la red interna y a las reglas del proxy de egress: ninguna ruta NAT a Internet está disponible para los agentes, y todo tráfico externo pasa por el proxy de egress. Con Internet desactivado, el agente SHALL alcanzar únicamente hosts de modelo a través del proxy; con Internet activado, alcanzará hosts de modelo y los sitios listados en su allowlist (o cualquier sitio si la lista contiene `*` como única entrada).

#### Scenario: Agent without Internet
- **WHEN** un agente sin Internet intenta conectar con un dominio externo
- **THEN** la conexión falla, mientras que sus llamadas al modelo a través del Model Proxy tienen éxito

#### Scenario: NAT route unavailable
- **WHEN** un agente intenta alcanzar un host externo saltándose el proxy de egress (p. ej. sin usar `http_proxy`)
- **THEN** la conexión falla: no hay ruta NAT disponible para los agentes

#### Scenario: Allowlist still enforced with Internet enabled
- **WHEN** un agente con Internet activado intenta conectar con un sitio fuera de su allowlist a través del proxy
- **THEN** la conexión falla, mientras que los sitios listados y los hosts de modelo siguen accesibles
