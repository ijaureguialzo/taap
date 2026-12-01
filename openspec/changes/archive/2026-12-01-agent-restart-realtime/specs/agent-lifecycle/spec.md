# Spec Delta

## ADDED Requirements

### Requirement: Visible restart on config change
Cuando un usuario aplica un cambio de configuración que afecta a la config renderizada o al spec del contenedor, el sistema SHALL reiniciar el contenedor apropiado y SHALL notificar a los clientes la transición a «starting» en tiempo real.

#### Scenario: Restart from web on model change
- **WHEN** un usuario cambia el modelo de un agente desde la web y guarda
- **THEN** el sistema reinicia el contenedor y los clientes conectados ven la transición a «starting» y luego a «idle», sin recargar la página

#### Scenario: Restart from iOS settings on auto_restart change
- **WHEN** un usuario alterna `auto_restart` en la hoja de ajustes de la app
- **THEN** el contenedor se recrea con la nueva política de restart y los clientes ven la transición

### Requirement: Approvals resolved on restart
Cuando un agente se reinicia por aplicación de configuración, la aprobación pendiente del turno que moría SHALL quedar resuelta y la tarjeta desaparece de los clientes.

#### Scenario: Stale approval card disappears on restart
- **WHEN** un agente está esperando aprobación y aplica un cambio de configuración que reinicia el contenedor
- **THEN** la aprobación pendiente se marca resuelta y desaparece de la web, sin persistir como tarjeta fantasma

## MODIFIED Requirements

### Requirement: Agent stop, start, recreate and destroy
El usuario SHALL poder detener, arrancar, reiniciar, recrear y borrar sus propios agentes. Recrear un agente SHALL conservar su estado persistido (workspace, sesión, memorias). Borrar un agente SHALL eliminar su contenedor y, con confirmación explícita del usuario, sus volúmenes. Cada transición de vida SHALL emitir su notificación en tiempo real («starting», «stopped», «offline», «error»); el reinicio SHALL resolver las aprobaciones pendientes y emitir la transición a «starting» de modo que los clientes la vean en vivo.

#### Scenario: Stop and start
- **WHEN** un usuario detiene un agente en ejecución y más tarde lo arranca de nuevo
- **THEN** el agente vuelve con su sesión y workspace anteriores intactos

#### Scenario: Destroy with confirmation
- **WHEN** un usuario borra un agente y confirma la eliminación de volúmenes
- **THEN** el contenedor y sus volúmenes se eliminan y el agente desaparece de la lista

#### Scenario: Restart emits starting and resolves pending approvals
- **WHEN** un usuario reinicia un agente en ejecución
- **THEN** los clientes ven la transición a «starting» en tiempo real y la aprobación pendiente (si existe) desaparece de la web
