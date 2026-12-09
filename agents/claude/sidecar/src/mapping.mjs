// Mapeo SDK Claude Agent -> eventos normalizados TAAP (design D1).
//
// El sidecar emite el shape EXACTO de `AgentEvent::toArray()` (mas
// `protocol: 1`): el adapter PHP es un pase-through que solo valida. El
// mapeo vive junto al SDK porque este evoluciona rapido; un bump del SDK es
// un rebuild de la imagen taap/agent-claude, nunca del orquestador.
//
// Messages crudos del SDK fijado (spike 1.1):
//   system/init    {session_id, tools, model, permissionMode, ...}
//   stream_event   {event: {type: 'content_block_delta', index, delta: {type: 'text_delta'|'thinking_delta', ...}}, ...}
//   assistant      {message: {content: [text|tool_use|thinking ...]}, ...}
//   user           {message: {content: [tool_result ...]}, tool_result_meta}
//   result         {session_id, is_error, subtype, result, num_turns, ...}

import { PROTOCOL_VERSION, encodeEvent } from './protocol.mjs';

/**
 * @typedef {{runId: string, sessionId: string|null, emit: (line: string) => void,
 *            now: () => Date, thinking: string, toolNames: Map<string, string>,
 *            partialTextBlocks: Set<number>, partialThinkingBlocks: Set<number>}} Ctx
 */

/**
 * Traduce un mensaje crudo del SDK a lineas TAAP v1.
 *
 * @param {object} msg mensaje SDK (system | assistant | user | result)
 * @param {Ctx} ctx
 * @returns {string[]} lineas JSONL (puede ser 0..n)
 */
export function mapSdkMessage(msg, ctx) {
  const { runId, emit, now } = ctx;
  const lines = [];
  const push = (type, payload) => lines.push(encodeEvent(type, payload, now()));
  // El buffer de razonamiento es del ctx (el turno, design D1): los bloques
  // `thinking` del SDK se emiten en vivo y se acumulan para el `result`.
  if (typeof ctx.thinking !== 'string') {
    ctx.thinking = '';
  }
  // Sets de bloques ya emitidos como parciales (stream_event): el mensaje
  // completo no los re-emite (2.3).
  if (!(ctx.partialTextBlocks instanceof Set)) {
    ctx.partialTextBlocks = new Set();
  }
  if (!(ctx.partialThinkingBlocks instanceof Set)) {
    ctx.partialThinkingBlocks = new Set();
  }

  if (!msg || typeof msg !== 'object') {
    return lines;
  }

  switch (msg.type) {
    // ---- asistente -------------------------------------------------
    case 'assistant': {
      const content = msg.message?.content;
      if (!Array.isArray(content)) {
        return lines;
      }
      for (const [blockIndex, block] of content.entries()) {
        if (!block || typeof block !== 'object') {
          continue;
        }
        // Bloques ya emitidos como deltas parciales (stream_event): no se
        // re-emiten aqui — el cliente ya los vio en vivo (2.3). El mensaje
        // completo se usa solo para correlacionar tool_use/tool_result.
        if (block.type === 'text' && typeof block.text === 'string' && block.text !== '') {
          if (!ctx.partialTextBlocks.has(blockIndex)) {
            push('message.delta', { run_id: runId, content: block.text });
          }
        } else if (block.type === 'tool_use') {
          push('tool.start', {
            run_id: runId,
            tool: String(block.name ?? 'tool'),
            args: isObject(block.input) ? block.input : {},
          });
        } else if (block.type === 'thinking' && typeof block.thinking === 'string' && block.thinking !== '') {
          // Razonamiento del SDK (extended thinking): se emite como flujo
          // SEPARADO del texto (antes se descartaba: «no va a la UI») y se
          // acumula para el `message.final` del result. Si ya se emitió por
          // stream_event (2.2), el acumulado del ctx ya lo contiene: no se
          // duplica.
          if (!ctx.partialThinkingBlocks.has(blockIndex)) {
            push('thinking.delta', { run_id: runId, content: block.thinking });
            ctx.thinking += block.thinking;
          }
        }
      }
      return lines;
    }

    // ---- deltas parciales (stream_event) ────────────────────────────
    // El SDK emite stream_event (content_block_delta) al streamtear: cada
    // delta de texto/razonamiento se emite como delta TAAP al nivel que ya
    // tienen Hermes, Pi, Codex y OpenCode (design D3).
    case 'stream_event': {
      const ev = msg.event;
      if (!ev || typeof ev !== 'object' || ev.type !== 'content_block_delta') {
        return lines;
      }
      const delta = ev.delta;
      if (!delta || typeof delta !== 'object') {
        return lines;
      }
      const blockIndex = typeof ev.index === 'number' ? ev.index : null;
      if (delta.type === 'text_delta' && typeof delta.text === 'string' && delta.text !== '') {
        push('message.delta', { run_id: runId, content: delta.text });
        if (blockIndex !== null) {
          ctx.partialTextBlocks.add(blockIndex);
        }
      } else if (delta.type === 'thinking_delta' && typeof delta.thinking === 'string' && delta.thinking !== '') {
        push('thinking.delta', { run_id: runId, content: delta.thinking });
        // Acumula el razonamiento en el ctx (el result lo emite como
        // `thinking` del message.final, igual que el mensaje completo).
        ctx.thinking += delta.thinking;
        if (blockIndex !== null) {
          ctx.partialThinkingBlocks.add(blockIndex);
        }
      }
      return lines;
    }

    // ---- resultados de herramientas (el CLI los devuelve como user) --
    case 'user': {
      const content = msg.message?.content;
      if (!Array.isArray(content)) {
        return lines;
      }
      for (const block of content) {
        if (!block || block.type !== 'tool_result') {
          continue;
        }
        const text = resultText(block.content);
        // El SDK 0.3.x devuelve el `tool_use_id` DENTRO del bloque (no en el
        // top-level del mensaje): correlacionamos contra el tool.start previo.
        const toolId = block.tool_use_id ?? msg.tool_use_id;
        const tool = (toolId && ctx.toolNames.get(toolId)) ?? 'tool';
        push('tool.result', {
          run_id: runId,
          tool,
          ok: !block.is_error,
          summary: truncate(text, 4000),
        });
      }
      return lines;
    }

    // ---- fin del turno ---------------------------------------------
    case 'result': {
      const text = typeof msg.result === 'string' ? msg.result : '';
      if (text !== '') {
        // El razonamiento completo del turno viaja SEPARADO del contenido
        // (puede ser vacío: modelo/sin extended thinking).
        push('message.final', { run_id: runId, content: text, thinking: ctx.thinking });
      }
      if (msg.is_error) {
        push('error', {
          message: resultErrorMessage(msg),
        });
        push('run.end', { run_id: runId, ok: false });
        push('status.change', { status: 'error' });
      } else {
        push('run.end', { run_id: runId, ok: true });
        push('status.change', { status: 'idle' });
      }
      return lines;
    }

    // ---- resto de system: no van a la pipeline ----------------------
    // (init, commands_changed, session_state_changed, ...): el sondeo y el
    // estado los cubre la ruta get_state/status del orquestador.
    default:
      return lines;
  }
}

/**
 * Contenido de un tool_result a texto plano (string | bloques).
 * @param {unknown} content
 */
function resultText(content) {
  if (typeof content === 'string') {
    return content;
  }
  if (Array.isArray(content)) {
    return content
      .map((b) => (b && typeof b === 'object' && typeof b.text === 'string' ? b.text : ''))
      .join('');
  }
  return '';
}

/**
 * Mensaje de error legible para el evento `error` de un result fallido.
 * @param {object} msg
 */
function resultErrorMessage(msg) {
  const base = typeof msg.result === 'string' && msg.result !== '' ? msg.result : null;
  if (base) {
    return truncate(base, 1000);
  }
  if (Array.isArray(msg.errors) && msg.errors.length > 0) {
    return truncate(msg.errors.filter(Boolean).join('; '), 1000);
  }
  return `Claude: ${msg.subtype ?? 'error'}`;
}

/**
 * @param {unknown} v
 */
function isObject(v) {
  return v && typeof v === 'object' && !Array.isArray(v);
}

/**
 * @param {string} s
 * @param {number} max
 */
function truncate(s, max) {
  return s.length > max ? s.slice(0, max - 1) + '…' : s;
}

export { PROTOCOL_VERSION };
