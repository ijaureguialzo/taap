# Proposal

## Why

Los administradores necesitan controlar qué runtimes pueden elegir los usuarios al crear agentes sin retirar el soporte del sistema ni interrumpir los agentes ya existentes. Actualmente, los cinco runtimes registrados se ofrecen siempre y no existe un ajuste global para restringir esa selección.

## What Changes

- Añadir a «Ajustes del sistema» una sección administrativa con un checkbox por cada runtime registrado: Pi, Hermes, Claude Code, Codex y OpenCode.
- Habilitar todos los runtimes por defecto en instalaciones nuevas y en instalaciones existentes que todavía no tengan el ajuste persistido.
- Filtrar los runtimes desactivados de la creación de agentes en la web, la API v1 y la aplicación iOS, incluyendo validación en servidor para impedir creaciones directas con un runtime desactivado.
- Ocultar de los selectores de creación las plantillas cuyo runtime esté desactivado, conservándolas para que vuelvan a estar disponibles al reactivarlo.
- Mantener inmutable el runtime de un agente tras su creación y permitir que los agentes existentes sigan funcionando, reiniciándose y editando su configuración aunque su runtime quede desactivado para nuevas creaciones.
- Permitir desactivar todos los runtimes; en ese caso, la creación queda deshabilitada y los clientes muestran un estado vacío explicativo.
- Cambiar `GET /api/v1/runtimes` para exponer los runtimes habilitados para creación, manteniendo intactos el registro interno y el filtrado de modelos por cualquier runtime soportado.

## Capabilities

### New Capabilities

Ninguna.

### Modified Capabilities

- `system-settings`: añadir la configuración administrativa global de disponibilidad de runtimes y sus valores por defecto.
- `agent-runtimes`: distinguir entre runtimes soportados por el registro y runtimes habilitados para crear agentes, y ajustar el registro expuesto a clientes.
- `agent-lifecycle`: exigir un runtime habilitado durante la creación, preservar los agentes existentes y filtrar las plantillas no disponibles.
- `ios-client`: limitar el selector de creación a los runtimes habilitados por el servicio y cubrir el estado sin runtimes disponibles.

## Impact

- Ajustes del sistema: componente Livewire, vista, persistencia mediante `App\Support\Settings`, textos localizados y pruebas de administración.
- Creación de agentes: componente Livewire web, validación de `AgentController@store` y selectores de plantillas en web e iOS.
- API pública: respuesta de `RuntimeController@index`; la validación de `AgentController@update` y `ModelController@index` debe seguir aceptando runtimes soportados aunque estén desactivados para creación.
- Cliente iOS: selector de runtimes, filtrado de plantillas y estado vacío de creación, con localización en castellano, inglés y euskera.
- No se prevén cambios en adaptadores, contenedores, imágenes, modelos de agentes persistidos ni dependencias externas.
