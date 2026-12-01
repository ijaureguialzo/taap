# Spec Delta

## MODIFIED Requirements

### Requirement: Explorador web de ficheros
El sistema SHALL ofrecer una sección web accesible desde el menú superior como "Archivos", visible para todos los usuarios autenticados, que muestre un árbol navegable de carpetas y ficheros. Solo las carpetas SHALL ser navegables desde su nombre: el nombre de un fichero se muestra como texto sin enlace de navegación, y sus acciones (descargar, renombrar, borrar) permanecen disponibles. El usuario SHALL poder crear carpetas, subir ficheros, renombrar carpetas y ficheros y borrar carpetas y ficheros; el borrado de carpetas, por ser recursivo, SHALL requerir confirmación.

#### Scenario: Crear carpeta y subir fichero
- **WHEN** un usuario crea la carpeta `datos/pruebas` y sube `fichero.txt` dentro de ella
- **THEN** la carpeta y el fichero aparecen en el explorador con sus rutas Unix y el fichero queda guardado en el almacenamiento físico del usuario

#### Scenario: Renombrar y borrar
- **WHEN** un usuario renombra un fichero y borra una carpeta con contenido
- **THEN** el fichero pasa a la nueva ruta y la carpeta con su contenido desaparece tras la confirmación de borrado recursivo

#### Scenario: Nombre inválido
- **WHEN** un usuario crea o renombra una entrada con un nombre que contiene caracteres no válidos para el sistema de archivos o que ya existe en el destino
- **THEN** el sistema lo rechaza con un error de validación y no modifica nada

#### Scenario: El nombre de un fichero no navega
- **WHEN** un usuario ve un fichero en el explorador
- **THEN** su nombre se muestra como texto sin enlace (no hay acción de navegación sobre él) y sus acciones de descargar, renombrar y borrar siguen disponibles

### Requirement: Configuración de carpetas por agente
La configuración de cada agente SHALL permitir añadir, editar y borrar múltiples carpetas del sistema de archivos compartido, cada una con un modo `desactivada`, `solo lectura` o `lectura/escritura`. El propietario del agente solo podrá seleccionar carpetas dentro de su propio directorio de usuario; el administrador podrá seleccionar cualquier carpeta del árbol. El navegador del selector SHALL listar únicamente carpetas: los ficheros no aparecen en él. Una carpeta en modo `desactivada` no SHALL estar expuesta al agente.

#### Scenario: El propietario añade una carpeta
- **WHEN** el propietario añade la carpeta `/proyectos` de su propio directorio con modo lectura/escritura a su agente
- **THEN** la carpeta figura en la configuración del agente con ese modo y el contenedor del agente la expone al agente

#### Scenario: El administrador conecta una carpeta de otro usuario
- **WHEN** un administrador conecta a un agente una carpeta que no pertenece al directorio del propietario del agente
- **THEN** la carpeta queda expuesta al agente y, en la vista del propietario, se muestra con su ruta completa marcada como externa

#### Scenario: Cambio de modo
- **WHEN** se cambia y guarda el modo de una carpeta configurada
- **THEN** el contenedor del agente se re-provisiona con los nuevos montajes y el agente reanuda su sesión sin perder estado

#### Scenario: El selector solo lista carpetas
- **WHEN** un usuario navega por el selector de carpetas compartidas de un agente en una ruta que contiene ficheros y carpetas
- **THEN** solo ve las carpetas: ningún fichero aparece en la lista del selector

### Requirement: Formato de rutas Unix
Todas las rutas del sistema de archivos SHALL mostrarse en formato Unix (comenzando por `/`, sin barra final, sin componentes `.` o `..`), p. ej. `/datos/pruebas/fichero.txt`. En las vistas del propietario del agente (su explorador y la configuración del agente) las rutas se presentarán relativas a su directorio de usuario; en las vistas del administrador y en las referencias del propio agente se presentarán relativas a la raíz física. El punto de montaje interno del contenedor del agente no SHALL aparecer como prefijo en ninguna vista de usuario.

#### Scenario: El mismo fichero en distintas vistas
- **WHEN** la usuaria `ana` tiene un fichero en `proyectos/ideas.txt` de su directorio de inicio
- **THEN** en el explorador de ana y en la configuración de sus agentes aparece como `/proyectos/ideas.txt`, en el explorador del administrador como `/ana/proyectos/ideas.txt` y el agente lo referencia bajo su punto de montaje como `/ana/proyectos/ideas.txt`

#### Scenario: Ruta no canónica
- **WHEN** un cliente (interfaz o API) solicita una ruta que no está en formato canónico (relativa, con barras dobles, con `..` o con barra final)
- **THEN** el sistema la normaliza a su forma canónica o, si al resolverla queda fuera de la raíz permitida, la rechaza con error

#### Scenario: Carpetas conectadas sin prefijo de montaje
- **WHEN** un usuario ve la lista de carpetas compartidas ya conectadas en la ficha de un agente
- **THEN** cada ruta se presenta en la notación de su vista (relativa a su directorio de usuario si es el propietario, relativa a la raíz física si es administrador), sin el prefijo del punto de montaje interno del agente
