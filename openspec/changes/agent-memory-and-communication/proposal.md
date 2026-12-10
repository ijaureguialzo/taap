# Proposal

## Why

Los agentes de TAAP hoy tienen dos carencias complementarias. Por un lado, «memoria»: la única continuidad entre peticiones es la sesión del runtime, cuyo historial se compacta y pierde detalle al crecer la conversación, así que cuando el usuario vuelve horas después la conversación se siente fresca. Por otro lado, los agentes trabajan aislados: un agente no puede hablar con otro, aunque pertenezcan al mismo usuario. Se quiere que los agentes se comporten como lo hacen en línea de comandos — recordar entre peticiones y hablar entre sí —.

## What Changes

- **Memoria por agente (largo plazo)**: registro persistente por agente con recuerdos curadables, visibles y borrables desde una nueva sección «Memoria» de los ajustes del agente. Los recuerdos pueden escribirse desde el agente (herramientas MCP `recordar`/`releer`/`olvidar`, si el modelo lo decide) o desde el humano en la sección (al pedirlo).
- **Memoria entre turnos (curador)**: un job del orquestador sintetiza, a partir de los eventos persistidos del agente (`agent_events`/`chat_messages`), lo que ocurre entre turno y turno, y deja esa síntesis disponible para inyectarse en el contexto de cada turno. El modelo usado por el curador es configurable en la nueva sección de ajustes del sistema (ver abajo).
- **Compartición de memoria**: botón en la sección «Memoria» que copia la memoria del agente en la sala de lectura compartida del usuario («Compartir recuerdos con el resto de agentes del usuario»); los demás agentes del usuario pueden **leer** esa sala pero no escribir ahí (evita drift: cada agente mantiene su memoria privada).
- **Comunicación entre agentes**: canal por usuario con un mensaje persistido por entrega; un agente del propietario puede iniciar una conversación con otro agente del mismo usuario. Entrega **síncrona** si el destinatario está listo para recibir mensajes; si está ocupado o offline, el mensaje se encola y se procesa al estar listo (mismo patrón FIFO del chat). Los mensajes del agente llegan al destinatario como mensajes de autoría de agente y aparecen en su chat.
- **Ajustes del sistema (nueva página admin)**: nueva sección «Ajustes del sistema» en la barra lateral (a la derecha de «Salud»), exclusiva de administradores, con los ajustes de memoria ya incluidos (modelo del curador). Es el lugar donde se moverán los ajustes generales en el futuro; en esta versión solo configuran los ajustes de memoria.

## Capabilities

### New Capabilities
- `agent-memory`: memoria persistente por agente (largo plazo), síntesis entre turnos y sala de lectura compartida por usuario.
- `agent-communication`: mensajes entre agentes del mismo usuario con entrega síncrona/encolada.
- `system-settings`: página admin de ajustes del sistema con la configuración de memoria (modelo del curador).

### Modified Capabilities
- `agent-chat`: los mensajes de autoría de agente (recibidos por el agente como entrega de mensaje) SHALL aparecer en el historial del chat del agente, visibles para el propietario y para el admin.

## Impact

- Nuevos modelos (`agent_memory`, `agent_canal_sala`, `agent_canal_mensaje`) y migraciones Postgres.
- Nuevos endpoints API v1 (memoria de un agente; canal/envío por usuario) y nuevas vistas Livewire (sección «Memoria» en ajustes del agente; página «Ajustes del sistema»).
- Nuevo job del orquestador (curador de entre turnos) con modelo del sistema configurable en `system-settings`.
- Nuevo servidor MCP integrado («memoria») disponible en los agentes, sin entrar en el catálogo MCP tradicional.
- Enrutamiento web y barra lateral: página «Ajustes del sistema» (admin).
- Tests: feature tests de memoria (CRUD, autoría, acceso por rol), de comunicación (envío síncrono/encolado, visibilidad) y de ajustes del sistema.
