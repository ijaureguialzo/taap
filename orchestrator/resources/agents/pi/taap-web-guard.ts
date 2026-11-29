/**
 * Taap web-guard (pi extension).
 *
 * Detecta respuestas de challenge anti-bot (el servidor rechaza la
 * conexion porque detecta un cliente automatico) y sustituye el resultado
 * de la tool por un mensaje claro: el usuario ve que el sitio rechazo la
 * peticion como bot, en vez del HTML bruto del challenge.
 *
 * No bloquea nada: deja pasar el flujo normal. Solo reescribe el resultado.
 */
import type { ExtensionAPI } from "@earendil-works/pi-coding-agent";
import { isBashToolResult } from "@earendil-works/pi-coding-agent";
import { isBotChallengeContent, buildBotBlockedMessage } from "../taap-web-guard-core.ts";

export default function (pi: ExtensionAPI) {
	pi.on("tool_result", async (event, ctx) => {
		if (!isBashToolResult(event)) {
			return;
		}

		const output = (event.content ?? [])
			.filter((b) => b !== null && typeof b === "object" && (b as { type?: string }).type === "text")
			.map((b) => (b as { text?: string }).text ?? "")
			.join("\n");

		if (!isBotChallengeContent(output)) {
			return;
		}

		return {
			content: [{ type: "text" as const, text: buildBotBlockedMessage() }],
			isError: true,
		};
	});
}
