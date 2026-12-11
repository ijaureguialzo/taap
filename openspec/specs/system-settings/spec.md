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
