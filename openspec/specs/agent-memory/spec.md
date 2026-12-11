# agent-memory Specification

## Purpose

Agrega memoria persistente por agente: recuerdos curadables a largo plazo, una síntesis entre turnos producida por un job de la aplicación, y una sala de lectura compartida por usuario. La memoria mejora la continuidad de la conversación sin depender de la ventana de contexto del runtime.

## Requirements

### Requirement: Memoria persistente por agente
El sistema SHALL mantener una memoria por agente con recuerdos de texto y metadatos (autor, fecha de creación y de última modificación). Cada recuerdo SHALL poder consultarse, editar y borrar por el propietario del agente; el administrador SHALL poder consultar, editar y borrar todos los recuerdos de todos los agentes.

#### Scenario: Propietario consulta la memoria de su agente
- **WHEN** el propietario abre la sección «Memoria» de los ajustes del agente
- **THEN** ve los recuerdos de ese agente (texto y metadatos), y puede buscar, editar y borrar los suyos

#### Scenario: Admin ve todos los recuerdos
- **WHEN** un administrador abre la memoria de un agente que no es suyo
- **THEN** ve y puede editar y borrar los recuerdos de ese agente

### Requirement: Escritura de memoria por el agente
El sistema SHALL exponer al agente herramientas de memoria (recordar, releer y olvidar). El agente SHALL poder escribir, consultar y borrar su propia memoria si el modelo lo decide; el contenido SHALL ser privado por agente y no SHALL ser visible para otros agentes.

#### Scenario: El agente recuerda algo
- **WHEN** durante un turno el agente llama a «recordar» con un texto
- **THEN** el recuerdo persiste en la memoria privada del agente y queda visible en la sección «Memoria»

#### Scenario: Consulta de memoria por el agente
- **WHEN** el agente llama a «releer» con una consulta
- **THEN** recibe los recuerdos coincidentes del agente, sin otros agentes ni datos ajenos

### Requirement: Acceso restringido entre usuarios
El sistema SHALL denegar el acceso a la memoria de un agente a cualquier usuario que no sea su propietario ni un administrador.

#### Scenario: Otro usuario deniega
- **WHEN** un usuario intenta leer o modificar la memoria de un agente ajeno
- **THEN** el sistema responde con error (403) y no revela contenido

### Requirement: Síntesis entre turnos (curador)
El sistema SHALL ejecutar un job de síntesis entre turnos que, a partir de los eventos y mensajes persistidos de un agente, produzca una síntesis persistida que pueda inyectarse en el contexto del siguiente turno. El modelo usado por el curador SHALL venir de la configuración del sistema (ver `system-settings`) y SHALL poder cambiarse sin reiniciar el orquestador.

#### Scenario: Síntesis tras un turno
- **WHEN** un turno del agente termina y el curador se ejecuta
- **THEN** la síntesis queda persistida y el contexto del siguiente turno la incluye

#### Scenario: Falla del modelo del curador
- **WHEN** el modelo del curador no está disponible o falla
- **THEN** el trabajo reporta el fallo, la síntesis no se actualiza y los demás agentes siguen funcionando

### Requirement: Sala de lectura compartida (compartir recuerdos)
El propietario del agente SHALL poder pulsar el botón «Compartir recuerdos con el resto de agentes del usuario»: la memoria actual del agente se copia en la sala de lectura compartida del usuario. La sala SHALL ser de solo lectura para los demás agentes del usuario; cada agente mantiene su memoria privada y nadie puede escribir en la sala. El administrador SHALL poder ver y editar la sala.

#### Scenario: Compartir con los agentes hermanos
- **WHEN** el propietario pulsa «Compartir recuerdos con el resto de agentes del usuario»
- **THEN** los recuerdos del agente aparecen en la sala de lectura compartida del usuario y cualquier agente del usuario puede releerlos en su siguiente turno

#### Scenario: La sala es solo lectura
- **WHEN** un agente intenta escribir en la sala de lectura compartida
- **THEN** el sistema rechaza la escritura y la sala no cambia

#### Scenario: Admin gestiona la sala
- **WHEN** un administrador abre la sala de lectura compartida de un usuario
- **THEN** la ve y puede editarla desde los ajustes del sistema
