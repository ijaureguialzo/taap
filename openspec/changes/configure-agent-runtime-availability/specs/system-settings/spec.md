# Spec Delta

## ADDED Requirements

### Requirement: Selector administrativo de runtimes habilitados
El sistema SHALL mostrar en «Ajustes del sistema» un checkbox por cada runtime del registro y SHALL permitir al administrador guardar qué runtimes están habilitados para crear agentes, incluida una selección vacía.

#### Scenario: Administrador desactiva un runtime
- **WHEN** un administrador desmarca un runtime y guarda los ajustes
- **THEN** la selección queda persistida y ese runtime queda deshabilitado para nuevas creaciones sin modificar el registro

#### Scenario: Administrador desactiva todos los runtimes
- **WHEN** un administrador desmarca todos los runtimes y guarda los ajustes
- **THEN** la configuración vacía se acepta y quedan todos deshabilitados para nuevas creaciones

#### Scenario: Usuario no administrador
- **WHEN** un usuario no administrador intenta acceder al ajuste
- **THEN** el acceso se rechaza conforme a la protección administrativa de la página y la configuración no cambia

### Requirement: Disponibilidad habilitada por defecto
El sistema SHALL considerar habilitados todos los runtimes registrados cuando no exista una selección persistida y SHALL habilitar por defecto los runtimes añadidos posteriormente al registro.

#### Scenario: Instalación sin ajuste persistido
- **WHEN** una instalación nueva o existente no tiene todavía una selección de runtimes guardada
- **THEN** Pi, Hermes, Claude Code, Codex y OpenCode están habilitados para crear agentes

#### Scenario: Runtime nuevo en el registro
- **GIVEN** una selección de disponibilidad ya guardada
- **WHEN** se añade un nuevo runtime al registro
- **THEN** el nuevo runtime aparece marcado en los ajustes y habilitado para crear agentes hasta que un administrador lo desactive
