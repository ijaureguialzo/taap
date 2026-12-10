# Spec Delta

## ADDED Requirements

### Requirement: Conversation auto-follow
El historial del chat SHALL seguir al final de la conversación en tiempo real (deltas del agente incluidos) mientras el usuario esté adherido al final. El sistema SHALL desactivar el seguimiento en cuanto el usuario desplaza el historial hacia arriba del final, y SHALL reactivarlo en cuanto el usuario regresa al extremo (o pulsa el botón "Ir al final"), sin mover la posición de lectura mientras el usuario está leyendo histórico.

#### Scenario: Streaming al final
- **WHEN** el agente produce contenido en streaming y el usuario está adherido al final de la conversación
- **THEN** el historial se desplaza de modo que el último contenido visible siempre queda dentro del área visible del chat

#### Scenario: Usuario leyendo histórico
- **WHEN** el usuario desplaza el historial hacia arriba (lejano del final) y el agente sigue produciendo contenido
- **THEN** el historial no se desplaza y el usuario puede leer el contenido sin interrupción

#### Scenario: Usuario regresa al final
- **WHEN** el usuario que estaba leyendo histórico desplaza el historial de nuevo al extremo
- **THEN** el seguimiento se reactiva y el historial vuelve a adherirse al final (incluido el contenido ya producido)

### Requirement: "Ir al final" button
El chat SHALL ofrecer un botón visible «Ir al final» (con etiqueta legible y accesible) que muestra el mensaje más reciente cuando el usuario ha subido del final de la conversación. Al pulsarlo, la conversación SHALL desplazarse instantáneamente (sin animación) hasta el extremo inferior del historial, dejando el scrollbar apoyado en el extremo, y el botón SHALL ocultarse en cuanto el usuario está adherido al final.

#### Scenario: Botón visible al subir
- **WHEN** el usuario desplaza el historial hacia arriba del final
- **THEN** el botón «Ir al final» aparece y el historial no se mueve

#### Scenario: Pulsar el botón
- **WHEN** el usuario pulsa el botón «Ir al final»
- **THEN** el historial se desplaza instantáneamente hasta el extremo inferior y el scrollbar queda apoyado en el extremo, sin animación ni rebote

#### Scenario: Adherido al final
- **WHEN** el usuario está adherido al final de la conversación (al cargar, al enviar, al recibir el mensaje final o tras pulsar el botón)
- **THEN** el botón «Ir al final» está oculto
