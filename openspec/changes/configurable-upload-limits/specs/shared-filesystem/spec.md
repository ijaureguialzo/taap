# Spec Delta

## ADDED Requirements

### Requirement: Límite de tamaño de subida configurable
El sistema SHALL aplicar un único límite de tamaño de subida definido por el despliegue mediante variables de entorno, con 1 GiB como valor por defecto. Ese límite SHALL ser coherente en el explorador web y en la API: las capas intermedias (intérprete PHP, subida temporal de la interfaz y tope de aplicación) no SHALL imponer un tope efectivo menor que el configurado.

#### Scenario: Subida por debajo del límite configurado
- **WHEN** un usuario sube un fichero de 500 MB con el límite en su valor por defecto (1 GiB), desde el explorador web o la API
- **THEN** la subida se completa y el fichero queda guardado en el almacenamiento físico

#### Scenario: Subida por encima del límite configurado
- **WHEN** un usuario sube un fichero que supera el límite configurado
- **THEN** el sistema lo rechaza con un error que indica el tope vigente (413 en la API) y no queda ningún fichero parcial en el destino

#### Scenario: El despliegue cambia el límite
- **WHEN** el administrador del despliegue fija el límite en un valor distinto (p. ej. 100 MB) mediante las variables de entorno y reinicia el orquestador
- **THEN** el explorador web y la API aceptan ficheros hasta ese valor y rechazan los que lo superan, sin cambios de código
