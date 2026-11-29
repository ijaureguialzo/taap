/**
 * Bot-detection guard para Pi (agent-egress-enforcement).
 *
 * Fichero puro (sin imports del SDK) para poder testearlo con node directo
 * (type stripping) sin depender de la instalacion del paquete.
 *
 * Detecta la respuesta de un sitio que rechaza la peticion por detectar
 * un cliente automatico (challenge anti-bot de Cloudflare y similares) y
 * produce un mensaje claro para el usuario en lugar del HTML del
 * challenge (que es basura para el modelo y no explica nada).
 */

// Patrones de challenge anti-bot. Conservador a proposito: un marcador
// demasiado amplio (p. ej. "access denied") causaria falsos positivos en
// una pagina normal que simplemente no existe o esta bloqueada por otro
// motivo.
const BOT_CHALLENGE_PATTERNS: RegExp[] = [
	/cf-challenge/i,
	/captcha-delivery/i,
	/cf-error/i,
	/cf-error-details/i,
	/Just a moment/i,
	/Checking your browser/i,
	/Please enable JS/i,
	/please enable js/i,
	/Enable JavaScript( and cookies)?/i,
	/Enable JavaScript to run the app/i,
];

/**
 * ¿El contenido del resultado de una tool es una pagina de challenge
 * anti-bot? Solo segun marcadores inequivocas, nunca por status code.
 */
export function isBotChallengeContent(text: string): boolean {
	if (typeof text !== "string" || text.length === 0) return false;
	return BOT_CHALLENGE_PATTERNS.some((re) => re.test(text));
}

/** Mensaje que el usuario debe ver (en vez del HTML bruto del challenge). */
export function buildBotBlockedMessage(): string {
	return [
		"El sitio rechazo la conexion porque detecta un cliente automatico",
		"(challenge anti-bot, p. ej. Cloudflare). No se pudo leer el contenido de la",
		"pagina desde este entorno: el servidor ignora las peticiones no humanas.",
		"Este no es un error de red: el servidor devuelve el challenge y descarta",
		"la peticion. Alternativas: esperar, o consultar la fuente desde otro medio.",
	].join("\n");
}
