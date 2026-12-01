# Spec Delta

## ADDED Requirements

### Requirement: Restart from the app
La aplicación SHALL ofrecer un botón de reinicio del agente (paridad con la web), invocando el mismo endpoint de vida (`POST /api/v1/agents/{id}/restart`) y mostrando la transición a «starting» en vivo (badge y estado del chat desde el canal).

#### Scenario: Restart from phone
- **WHEN** un usuario pulsa «Reiniciar» en la app y el agente está en ejecución
- **THEN** la app invoca el endpoint de restart y el badge refleja «starting» en vivo antes de volver a «idle»

#### Scenario: Restart disabled while starting
- **WHEN** el agente está en estado «starting»
- **THEN** el botón de restart queda deshabilitado hasta que el agente vuelve a «idle»
