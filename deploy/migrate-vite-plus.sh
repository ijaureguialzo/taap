#!/bin/sh
# Alinea la instalación de Vite+ (el proceso que pide el error original de
# `vp build`: "Run `vp migrate` to align the Vite alias, then run `vp install`").
#
# Hace lo siguiente sobre el orquestador (el proyecto con vite-plus):
#   1. Instala las dependencias si falta node_modules/.bin/vp.
#   2. Ejecuta `vp migrate --no-interactive`: reescribe el override/alias de
#      `vite` en package.json con el core que pinna la vite-plus instalada,
#      regenera package-lock.json y reinstala las dependencias.
#   3. Verifica que node_modules/vite quede alineado con ese core.
#
# Es idempotente: si ya está alineado, vp migrate reporta que el proyecto
# está al día y no cambia nada.
#
# Uso: deploy/migrate-vite-plus.sh

set -e

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
REPO_ROOT=$(CDPATH= cd -- "$SCRIPT_DIR/.." && pwd)
APP_DIR="$REPO_ROOT/orchestrator"

echo "migrate-vite-plus: orquestador: $APP_DIR"
cd "$APP_DIR"

if [ ! -x node_modules/.bin/vp ]; then
    echo "migrate-vite-plus: node_modules/.bin/vp no existe, instalando dependencias..."
    npm install --no-audit --no-fund
fi

echo "migrate-vite-plus: ejecutando 'vp migrate --no-interactive'..."
node_modules/.bin/vp migrate --no-interactive

echo
echo "migrate-vite-plus: verificando alineación del alias de vite..."
node <<'VERIFY'
const fs = require("node:fs");
const CORE_NAME = "@voidzero-dev/vite-plus-core";
const vitePlus = JSON.parse(fs.readFileSync("node_modules/vite-plus/package.json", "utf8"));
const spec = vitePlus.dependencies && vitePlus.dependencies.vite;
const match = typeof spec === "string" ? spec.match(/^npm:@voidzero-dev\/vite-plus-core@(.+)$/) : null;
if (!match) {
    console.error("migrate-vite-plus: vite-plus no fija un core propio (dependencies.vite); nada que verificar.");
    process.exit(1);
}
const expected = match[1];
let current = null;
try {
    current = JSON.parse(fs.readFileSync("node_modules/vite/package.json", "utf8"));
} catch { /* ausente */ }
const ok = current && current.name === CORE_NAME && current.version === expected;
console.log(`migrate-vite-plus: node_modules/vite = ${current ? `${current.name}@${current.version}` : "(ausente)"} (esperado ${CORE_NAME}@${expected})`);
if (!ok) {
    console.error("migrate-vite-plus: el alias de vite NO quedó alineado.");
    process.exit(1);
}
console.log("migrate-vite-plus: alias de vite alineado correctamente.");
VERIFY

echo
echo "migrate-vite-plus: listo. Revisa el resultado con: git status --short"
