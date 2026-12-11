# Imagen del agente Hermes.
#
# La imagen oficial trae: s6-overlay (si el gateway cae, lo reinicia en
# segundos - semantica 24/7), lectura de /opt/data/.env (override=True) y
# /opt/data/config.yaml, y el API server OpenAI-compatible en :8642
# (aiohttp, loopback por defecto).
#
# Decisiones de TAAP:
#   - CMD wrapper `sh -c` que borra /opt/data/gateway.sock stale antes de
#     `hermes gateway run` (ver nota de abajo); el wrapper va en
#     `hermes gateway run` para las mismas rutas que antes.
#   - API_SERVER_HOST=0.0.0.0 para que el orquestador hable con :8642 por
#     taap-internal (el bind por defecto es 127.0.0.1).
#   - La clave fuerte (API_SERVER_KEY) y la config (config.yaml) las escribe
#     el orquestador en el volumen /opt/data por agente; el .env del
#     contenedor es sobreescrito por el .env del volumen (override=True).
ARG TAAP_HERMES_BASE_IMAGE=nousresearch/hermes-agent:stable
FROM ${TAAP_HERMES_BASE_IMAGE}

ENV API_SERVER_ENABLED=true \
    API_SERVER_HOST=0.0.0.0

# Antes de arrancar el gateway: borrar el socket stale de un arranque
# anterior. Un stop unclean (docker rm -f, OOM, kill) deja el inode en el
# bind de /opt/data; el gateway de arranque entonces falla con "Address
# already in use" y cae en crash-loop (binds de Docker Desktop virtiofs
# no permiten stat ni rm desde dentro — #123761). A este punto no hay
# gateway vivo en el contenedor (su proceso muere con el contenedor), así
# que eliminar /opt/data/gateway.sock es seguro.
CMD ["sh", "-c", "rm -f /opt/data/gateway.sock 2>/dev/null; exec hermes gateway run"]
