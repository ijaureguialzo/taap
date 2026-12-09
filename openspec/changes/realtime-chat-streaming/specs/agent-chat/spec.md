# Spec Delta — agent-chat

## MODIFIED Requirements

### Requirement: Live events to web client
El cliente web SHALL recibir los eventos en vivo del agente a través del mismo canal que el orquestador emplea para difundirlos (canal público `agent.{id}`), el mismo que usan el resto de clientes: deltas de streaming (texto y razonamiento), cambios de estado, actividad de herramientas, aprobaciones y mensaje final, de modo que la respuesta del agente se muestre en el chat sin necesidad de recargar la página.

La entrega SHALL ser conforme a lo emitido: cada evento (delta, actividad, estado, aprobación, mensaje final) se difunde hacia los clientes **conforme el sistema lo emite**, sin esperar al mensaje final ni pasar por una cola con retardo. Los deltas de texto y razonamiento se coalescen en una cadencia acotada (un único evento por ventana de coalescencia, en el orden emitido), de modo que la tasa de eventos esté limitada por la cadencia y no por la tasa de tokens del modelo.

#### Scenario: Respuesta final sin recargar
- **WHEN** el agente termina de procesar un mensaje del usuario
- **THEN** el cliente web sustituye la burbuja «escribiendo…» por el mensaje finalizado y el historial se actualiza, sin que el usuario tenga que recargar la página

#### Scenario: Token streaming
- **WHEN** el agente está generando su respuesta
- **THEN** el texto (y el razonamiento) aparece progresivamente en la burbuja conforme se genera, sin esperar al mensaje final

#### Scenario: Delta visible apenas emitido
- **WHEN** el agente emite un delta de texto o de razonamiento
- **THEN** el cliente conectado lo muestra en la burbuja en el siguiente ciclo de render, sin acumulación previa en una cola y sin esperar a que termine el turno

#### Scenario: Coalescencia de deltas
- **WHEN** el agente emite varios deltas en la misma ventana de coalescencia
- **THEN** el sistema los publica como un único evento con el texto acumulado en el orden emitido, y el cliente lo pinta de una sola vez

#### Scenario: Status change without reload
- **WHEN** el agente cambia de estado (arrancar, trabajar, esperar aprobación, error, detenerse)
- **THEN** los clientes web conectados actualizan su indicador de estado (texto e icono) sin recargar la página, en la lista y en el detalle del agente

## ADDED Requirements

### Requirement: Client fallback without channel
Mientras hay un turno activo (hay una burbuja en streaming o el agente está trabajando), si el canal de eventos no está entregando, el cliente SHALL renovar la vista del chat por sondeo a una cadencia acotada, sin intervención del usuario: el estado del agente, la actividad de herramientas, el mensaje final y el **razonamiento del turno en un colapsable** deben seguir apareciendo en el chat aunque el websocket no entregue. El sondeo SHALL usar la misma regla de acceso que el chat (propietario o admin) y no SHALL exponer los deltas no persistidos (que solo existen en el canal en vivo): el razonamiento que pinta el respaldo es el del mensaje final ya persistido (`meta.thinking`), no un flujo en vivo.

#### Scenario: Canal caído durante un turno
- **GIVEN** un turno activo y el canal de eventos sin entregar (websocket caído o servidor de eventos inaccesible)
- **WHEN** pasa la cadencia de sondeo
- **THEN** el cliente renueva la vista por sondeo y muestra el estado, la actividad y el razonamiento del turno (en un colapsable) sin que el usuario recargue la página

#### Scenario: Razonamiento del turno en el respaldo
- **GIVEN** un turno cuyo mensaje final ya está persistido (con su `meta.thinking`)
- **WHEN** el cliente renueva la vista por sondeo
- **THEN** el razonamiento aparece en el colapsable del mensaje, igual que en la burbuja asientada, sin depender del canal

#### Scenario: Canal recuperado
- **WHEN** el canal de eventos vuelve a entregar
- **THEN** el cliente deja de sondar y vuelve al streaming por canal, sin duplicar mensajes

#### Scenario: Sin turno activo
- **WHEN** no hay ningún turno activo en el agente
- **THEN** el cliente no sondea (el historial ya está completo en el canal y en la BD)