// Fichero derivado de grants (design D3/D4): lo regenerado por el
// orquestador (BD -> fichero) en la raíz del volumen del agente.
//
// El sidecar lo lee en CADA `canUseTool` (fichero diminuto; ningún caché de
// mtime: la revocación surte efecto en la siguiente invocación). Cualquier
// anomalía (ausente, corrupto, parseo inválido, formato malo, agent_id
// distinto) significa CERO grants: nunca un fallo opaco ni auto-aprobación.

import fs from 'node:fs';

/**
 * Lee el fichero de grants y devuelve el conjunto de grant_keys válidos.
 * Cualquier problema -> Set vacío (fail-closed).
 *
 * @param {string} file
 * @param {number|null} agentId null = el sidecar no conoce su agente:
 *   formato/agent desconocidos -> conjunto vacío
 * @returns {Set<string>}
 */
export function loadGrants(file, agentId) {
  try {
    const raw = fs.readFileSync(file, 'utf8');
    const obj = JSON.parse(raw);
    if (!obj || typeof obj !== 'object' || Array.isArray(obj)) {
      return new Set();
    }
    if (obj.version !== 1) {
      return new Set();
    }
    if (agentId === null || obj.agent_id !== agentId) {
      return new Set();
    }
    if (!Array.isArray(obj.grants)) {
      return new Set();
    }
    const keys = new Set();
    for (const g of obj.grants) {
      if (g && typeof g === 'object' && typeof g.grant_key === 'string' && g.grant_key !== '') {
        keys.add(g.grant_key);
      }
    }
    return keys;
  } catch {
    return new Set();
  }
}
