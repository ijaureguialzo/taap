// Estado de sesion del sidecar (design D2).
//
// El SDK devuelve el `session_id` vigente en el mensaje `result` de cada
// turno. Lo persistimos en el volumen de datos (fichero PROPIO del sidecar:
// el ConfigRenderer nunca lo toca) y lo pasamos como `resume` en cada
// `query()`. Tras un reinicio del contenedor, el nuevo sidecar lo lee y
// reanuda con el contexto intacto.
//
// Los grants «permitir siempre» ya NO son un set de herramientas en este
// fichero: viven en /data/approvals.json (regenerado por el orquestador) y
// se leen fail-closed en cada canUseTool. Los always_allowed legacy se
// ignoran (se descartan).

import fs from 'node:fs';
import path from 'node:path';

const EMPTY = Object.freeze({ session_id: null });

/** @returns {{session_id: string|null}} */
export function loadSession(stateFile) {
  try {
    const raw = JSON.parse(fs.readFileSync(stateFile, 'utf8'));
    if (!raw || typeof raw !== 'object') {
      return { ...EMPTY };
    }
    return {
      session_id: typeof raw.session_id === 'string' && raw.session_id !== '' ? raw.session_id : null,
    };
  } catch {
    return { ...EMPTY };
  }
}

/**
 * Guarda el estado (escritura atomica: tmp + rename, sobrevive a un crash a
 * medias de escritura).
 *
 * @param {{session_id: string|null}} state
 */
export function saveSession(stateFile, state) {
  fs.mkdirSync(path.dirname(stateFile), { recursive: true });
  const tmp = `${stateFile}.tmp`;
  fs.writeFileSync(tmp, JSON.stringify({ session_id: state.session_id }, null, 2) + '\n');
  fs.renameSync(tmp, stateFile);
}
