# system-settings Specification

## Purpose

Agrega una página admin «Ajustes del sistema» donde se configuran ajustes del sistema. En esta versión, la página configura el ajuste de memoria correspondiente al curador entre turnos (el modelo que usa). La página está pensada para absorber en el futuro los ajustes generales de la aplicación sin rediseño.

## Requirements

### Requirement: Página de ajustes del sistema (admin)
El sistema SHALL presentar una página «Ajustes del sistema» en la barra lateral (a la derecha de «Salud»), visible y operable solo por administradores.

#### Scenario: Admin ve la página
- **WHEN** un administrador abre la barra lateral
- **THEN** ve la página «Ajustes del sistema» a la derecha de «Salud» y puede abrirla

#### Scenario: Usuario normal no ve la página
- **WHEN** un usuario no admin abre la barra lateral
- **THEN** la página no aparece en la navegación y no es accesible por URL (403)

### Requirement: Ajustes de memoria (modelo del curador)
El sistema SHALL permitir en la página de ajustes del sistema configurar el modelo usado por el curador entre turnos, con un valor por defecto del despliegue y validación de disponibilidad.

#### Scenario: Admin cambia el modelo del curador
- **WHEN** el admin guarda un modelo válido en «Ajustes del sistema»
- **THEN** el curador usa ese modelo en su siguiente ejecución

#### Scenario: Modelo rechazado
- **WHEN** el admin guarda un modelo inválido o no disponible en el despliegue
- **THEN** la página muestra el error y la configuración no cambia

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
