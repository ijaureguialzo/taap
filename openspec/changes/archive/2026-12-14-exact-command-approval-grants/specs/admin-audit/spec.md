# Spec Delta

## MODIFIED Requirements

### Requirement: Auditable admin actions
El sistema SHALL registrar, de forma atómica con la operación correspondiente, una entrada de auditoría para cada operación aplicable: `user.created`, `user.updated`, `user.disabled`, `user.reactivated`, `user.password_reset`, `user.deleted`, `registration.toggled`, `provider.created`, `provider.updated`, `provider.deleted`, `model.created`, `model.updated`, `model.deleted`, `mcp.created`, `mcp.updated`, `mcp.deleted`, `agent.destroyed`, `agent.approval.granted`, `agent.approval.revoked`.

#### Scenario: User deletion
- **WHEN** un admin borra a un usuario
- **THEN** el sistema registra la entrada con actor (admin que hizo el borrado), la acción `user.deleted`, el objetivo (id/email del usuario borrado) y el momento del borrado

#### Scenario: Atomicity on failure
- **WHEN** la escritura de la entrada de auditoría falla dentro de la misma transacción de la operación admin
- **THEN** la operación admin no se aplica y no queda ningún efecto parcial

#### Scenario: Same-request atomicity
- **WHEN** un admin completa una operación auditable (p. ej. crear un usuario)
- **THEN** la entrada de auditoría existe en la misma transacción que el cambio de recurso

#### Scenario: Grant granted
- **WHEN** un usuario aprueba «siempre» una invocación (grant persistido del agente)
- **THEN** el sistema registra la entrada con actor (el usuario que otorgó el grant), la acción `agent.approval.granted`, el objetivo (id del agente) y el momento, con la descripción legible guardada junto al grant en los metadatos

#### Scenario: Grant revoked
- **WHEN** un usuario revoca un grant del agente (desde la web o la API)
- **THEN** el sistema registra la entrada con actor (el usuario que revocó), la acción `agent.approval.revoked`, el objetivo (id del agente) y el momento, con la descripción legible de la invocación revocada en los metadatos
