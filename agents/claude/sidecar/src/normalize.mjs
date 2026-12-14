// Normalización de invocaciones exactas (design D2).
//
// El grant exacto se deriva de la invocación tal como la recibe el SDK:
//   grant_key = toolName + "\n" + JSON.stringify(canonicalize(input))
// donde `canonicalize` colapsa espacios internos (trim + whitespace
// colapsado a un único espacio) en strings, ordena las claves de los
// objetos (las de `undefined` se omiten; `null` se conserva) y deja los
// resto de valores tal cual. Así `git  status` y `git status` producen el
// mismo grant_key, pero `git status` y `git log` no.

const DISPLAY_MAX = 120;

/**
 * @param {string} s
 */
export function normalizeString(s) {
  return String(s).replace(/\s+/g, ' ').trim();
}

/**
 * @param {unknown} v
 */
export function canonicalize(v) {
  if (typeof v === 'string') {
    return normalizeString(v);
  }
  if (v === null || typeof v !== 'object') {
    return v; // number, boolean, null, undefined
  }
  if (Array.isArray(v)) {
    return v.map(canonicalize);
  }
  /** @type {Record<string, unknown>} */
  const out = {};
  for (const key of Object.keys(v).sort()) {
    const cv = canonicalize(v[key]);
    if (cv !== undefined) {
      out[key] = cv;
    }
  }
  return out;
}

/**
 * @param {string} toolName
 * @param {Record<string, unknown>} input
 */
export function grantKeyFor(toolName, input) {
  return `${toolName}\n${JSON.stringify(canonicalize(input ?? {}))}`;
}

function truncate(s, max) {
  return s.length > max ? s.slice(0, max - 1) + '…' : s;
}

/**
 * Texto legible corto de la invocación (para la tarjeta y la lista de
 * grants): Bash -> comando normalizado; resto -> `tool: primer arg útil`
 * (command/file_path/path/url/name/pattern/query), truncado a ~120 chars.
 *
 * @param {string} toolName
 * @param {Record<string, unknown>} input
 */
export function displayFor(toolName, input) {
  const args = input && typeof input === 'object' && !Array.isArray(input) ? input : {};

  if (toolName === 'Bash') {
    const cmd = typeof args.command === 'string' ? normalizeString(args.command) : '';
    return cmd !== '' ? cmd : 'Bash';
  }

  for (const key of ['command', 'file_path', 'path', 'url', 'name', 'pattern', 'query']) {
    const v = args[key];
    if (typeof v === 'string' && v.trim() !== '') {
      return truncate(`${toolName}: ${normalizeString(v)}`, DISPLAY_MAX);
    }
    if (typeof v === 'number' || typeof v === 'boolean') {
      return truncate(`${toolName}: ${v}`, DISPLAY_MAX);
    }
  }

  return truncate(toolName, DISPLAY_MAX);
}
