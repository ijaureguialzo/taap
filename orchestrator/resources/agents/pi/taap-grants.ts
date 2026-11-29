/**
 * Grants de «permitir siempre» para Pi (agent-approval-grants).
 *
 * Fichero puro (sin imports del SDK) para poder testearlo con node
 * directo (type stripping) sin depender de la instalacion del paquete.
 *
 * El fichero /data/approvals.json lo genera el orquestador (fuente de
 * verdad: BD). Este modulo lee y valida el fichero: nunca auto-aprueba
 * a ciegas — un fichero ausente o corrupto se trata como «sin grants».
 */

/**
 * Normaliza un comando bash: trim + espacios colapsados (misma regla del
 * lado del orquestador).
 */
export function normalizeCommand(command: string): string {
	return String(command ?? "").trim().replace(/\s+/g, " ");
}

/**
 * Parsea el contenido del fichero de grants. Devuelve solo entradas
 * validas ({command}). Ante cualquier duda, devuelve [] (fail-closed).
 */
export function parseGrantsFile(raw: string): string[] {
	try {
		const parsed = JSON.parse(raw);
		if (parsed === null || typeof parsed !== "object") return [];
		if (!Array.isArray(parsed.grants)) return [];
		const out: string[] = [];
		for (const entry of parsed.grants) {
			if (entry !== null && typeof entry === "object" && typeof entry.command === "string" && entry.command.length > 0) {
				const cmd = normalizeCommand(entry.command);
				if (cmd.length > 0) out.push(cmd);
			}
		}
		return out;
	} catch {
		return [];
	}
}

/**
 * ¿El comando esta grantado? Match exacto (tras normalizar).
 */
export function isGranted(command: string, grants: string[]): boolean {
	const normalized = normalizeCommand(command);
	if (normalized.length === 0) return false;
	return grants.includes(normalized);
}
