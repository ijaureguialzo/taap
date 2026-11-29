/**
 * Taap approval gate (pi extension).
 *
 * Pide confirmacion al usuario (via `ui.select` -> extension_ui_request
 * del modo RPC) antes de ejecutar cualquier comando bash:
 *   ready-once   -> se ejecuta una vez (sin persistir)
 *   always       -> se ejecuta y el orquestador persiste un grant (BD +
 *                   fichero /data/approvals.json regenerado)
 *   deny         -> se bloquea (el usuario ve el motivo en la conversacion)
 *
 * Grants de «siempre» (agent-approval-grants): el orquestador regenera
 * /data/approvals.json (fuente: BD); la extension lo lee en cada tool_call
 * y auto-aprueba un comando exacto grantado, sin dialog. Fail-closed: un
 * fichero ausente/corrupto se trata como «sin grants».
 *
 * Gate:
 *   TAAP_APPROVE_PATTERNS  coma-separado de substrings (default: "*" = todo)
 *   TAAP_APPROVE_TIMEOUT   ms maximo esperando respuesta (default: 300000)
 *
 * Auto-aprobacion del FS compartido (shared-filesystem 6.4): el orquestador exporta los paths
 * montados (TAAP_FS_RW / TAAP_FS_RO); un comando que solo toca esos paths y
 * respeta los modos (lecturas en ro, escrituras solo en rw) se ejecuta sin
 * dialog (taap-fs-policy.ts). El resto mantiene la decision de aprobacion.
 */
import * as fs from "node:fs";
import * as path from "node:path";
import type { ExtensionAPI } from "@earendil-works/pi-coding-agent";
import { isToolCallEventType } from "@earendil-works/pi-coding-agent";
import { fsPolicy } from "../taap-fs-policy.ts";
import { normalizeCommand, parseGrantsFile, isGranted } from "../taap-grants.ts";

const patterns = (process.env.TAAP_APPROVE_PATTERNS ?? "*")
	.split(",")
	.map((s) => s.trim())
	.filter((s) => s.length > 0);

const timeout = Number(process.env.TAAP_APPROVE_TIMEOUT ?? 300_000);

// Paths del FS compartido montados (coma-separados, canonicos desde /fs).
const fsRw = (process.env.TAAP_FS_RW ?? "")
	.split(",")
	.map((s) => s.trim())
	.filter((s) => s.length > 0);
const fsRo = (process.env.TAAP_FS_RO ?? "")
	.split(",")
	.map((s) => s.trim())
	.filter((s) => s.length > 0);

function isGated(command: string): boolean {
	if (patterns.includes("*")) {
		return true;
	}
	return patterns.some((p) => command.includes(p));
}

function loadGrants(): string[] {
	try {
		const filePath = path.resolve(import.meta.dirname, "../approvals.json");
		const raw = fs.readFileSync(filePath, "utf8");
		return parseGrantsFile(raw);
	} catch {
		return [];
	}
}

export default function (pi: ExtensionAPI) {
	pi.on("tool_call", async (event, ctx) => {
		if (!isToolCallEventType("bash", event) || !ctx.hasUI) {
			return;
		}

		const command = String(event.input.command ?? "");
		if (!isGated(command)) {
			return;
		}

		// Grants de «siempre» (fichero derivado del orquestador, fail-closed).
		if (isGranted(command, loadGrants())) {
			return;
		}

		// Auto-aprobacion: el comando queda dentro del FS montado y respeta
		// los modos (6.4). Sin montados, fsPolicy devuelve null y todo pasa
		// por el dialog, como antes.
		if (fsPolicy(command, fsRw, fsRo) === "auto") {
			return;
		}

		// select (once/always/deny). El titulo muestra el comando tal cual:
		// el orquestador persiste el command exacto del dialog.
		const choice = await ctx.ui.select(
			command,
			["once", "always", "deny"],
			{ timeout },
		);

		// Timeout / cancelado / undefined = deniega (fail-closed).
		if (choice !== "once" && choice !== "always") {
			return { block: true, reason: "El usuario denegó la ejecución del comando." };
		}
		// "once" y "always" dejan pasar el comando. El grant de "always"
		// lo persiste el orquestador (BD) y el fichero se regenera desde
		// la BD: la extension nunca escribe grants.
	});
}
