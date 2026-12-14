// Grants exactos del fichero derivado /data/approvals.json (design D4 + spec
// agent-chat / agent_approval_grants): el sidecar los lee en CADA canUseTool
// y auto-aprueba solo la invocación exacta; ausente, corrupto, formato malo
// o agent_id distintos -> cero grants (dialog).

import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

import { assistantMsg, bootSidecar, cmd, resultMsg, userMsg, waitFor } from './helpers.mjs';
import { grantKeyFor } from '../src/normalize.mjs';

function scratch(prefix) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), prefix));
  return { dir, cfg: path.join(dir, 'claude.json'), state: path.join(dir, 'session-state.json'), approvals: path.join(dir, 'approvals.json') };
}

function writeGrants(approvalsFile, agentId, grants) {
  const payload = { version: 1, agent_id: agentId, grants: grants.map((g) => ({ grant_key: g.grant_key, display: g.display })) };
  fs.writeFileSync(approvalsFile, JSON.stringify(payload, null, 2) + '\n');
}

/** Sidecar con un SDK falso que invoca canUseTool una vez y termina. */
function bootWithToolCall({ dir, agentId = 7, queryExtra }) {
  const cfg = path.join(dir, 'claude.json');
  const state = path.join(dir, 'session-state.json');
  const query = function (q) {
    return {
      async *[Symbol.asyncIterator]() {
        yield assistantMsg([{ type: 'tool_use', id: 't1', name: 'Bash', input: { command: 'git status' } }]);
        const decision = await q.options.canUseTool('Bash', { command: 'git status' }, { signal: new AbortController().signal });
        queryExtra?.(decision);
        yield userMsg([{ tool_use_id: 't1', type: 'tool_result', content: 'ok', is_error: false }]);
        yield resultMsg('Listo.', { sessionId: 'S-G' });
      },
    };
  };
  return bootSidecar({ query, configPath: cfg, stateFile: state, approvalsFile: path.join(dir, 'approvals.json'), agentId });
}

test('grant presente: canUseTool auto-aprueba sin emitir approval.request', async () => {
  const s = scratch('taap-grants-ok-');
  writeGrants(s.approvals, 7, [{ grant_key: grantKeyFor('Bash', { command: 'git status' }), display: 'git status' }]);

  let decision = null;
  const side = bootWithToolCall({ dir: s.dir, agentId: 7, queryExtra: (d) => { decision = d; } });
  side.sendLine(cmd({ id: 'p1', type: 'prompt', message: 'git status' }));
  await waitFor(side, (e) => e.type === 'run.end');

  assert.equal(decision?.behavior, 'allow', 'un grant exacto auto-aprueba');
  assert.equal(decision?.decisionClassification, 'user_permanent');

  const reqs = side.lines.filter((l) => JSON.parse(l).type === 'approval.request');
  assert.equal(reqs.length, 0, 'no se emite approval.request si hay grant');
});

test('fichero ausente / corrupto / formato malo / agent_id distinto: dialog', async () => {
  for (const [label, write] of [
    ['ausente', null],
    ['corrupto', (approvals) => fs.writeFileSync(approvals, 'esto no es json{')],
    ['version mala', (approvals) => fs.writeFileSync(approvals, JSON.stringify({ version: 2, agent_id: 7, grants: [] }))],
    ['agent_id distinto', (approvals) => writeGrants(approvals, 99, [{ grant_key: grantKeyFor('Bash', { command: 'git status' }), display: 'git status' }])],
  ]) {
    const s = scratch('taap-grants-dialog-');
    if (write) {
      write(s.approvals);
    }
    const side = bootWithToolCall({ dir: s.dir, agentId: 7 });
    side.sendLine(cmd({ id: 'p1', type: 'prompt', message: 'git status' }));
    const req = await waitFor(side, (e) => e.type === 'approval.request');
    assert.ok(req, `${label}: se presenta el dialog`);
    // resolver deny para que el test termine
    side.sendLine(cmd({ id: 'r1', type: 'approval_response', approval_id: req.payload.id, approved: false, option: 'deny' }));
    await waitFor(side, (e) => e.type === 'run.end');
  }
});

test('grant exacto para «git status» no aprueba «git log»', async () => {
  const s = scratch('taap-grants-exact-');
  writeGrants(s.approvals, 7, [{ grant_key: grantKeyFor('Bash', { command: 'git status' }), display: 'git status' }]);

  const cfg = path.join(s.dir, 'claude.json');
  const state = path.join(s.dir, 'session-state.json');
  const query = function (q) {
    return {
      async *[Symbol.asyncIterator]() {
        yield assistantMsg([{ type: 'tool_use', id: 't1', name: 'Bash', input: { command: 'git log' } }]);
        const decision = await q.options.canUseTool('Bash', { command: 'git log' }, { signal: new AbortController().signal });
        yield userMsg([{ tool_use_id: 't1', type: 'tool_result', content: 'ok', is_error: false }]);
        yield resultMsg('Listo.', { sessionId: 'S-G' });
      },
    };
  };
  const side = bootSidecar({ query, configPath: cfg, stateFile: state, approvalsFile: s.approvals, agentId: 7 });
  side.sendLine(cmd({ id: 'p1', type: 'prompt', message: 'git log' }));
  const req = await waitFor(side, (e) => e.type === 'approval.request');
  assert.ok(req, 'git log sigue pidiendo dialog');
  side.sendLine(cmd({ id: 'r1', type: 'approval_response', approval_id: req.payload.id, approved: false, option: 'deny' }));
  await waitFor(side, (e) => e.type === 'run.end');
});

test('cada canUseTool re-lee el fichero (la revocación surte efecto sin reinicio)', async () => {
  const s = scratch('taap-grants-reread-');
  writeGrants(s.approvals, 7, [{ grant_key: grantKeyFor('Bash', { command: 'git status' }), display: 'git status' }]);

  const cfg = path.join(s.dir, 'claude.json');
  const state = path.join(s.dir, 'session-state.json');
  let decisions = [];
  const query = function (q) {
    let turn = 0;
    return {
      async *[Symbol.asyncIterator]() {
        turn += 1;
        yield assistantMsg([{ type: 'tool_use', id: `t${turn}`, name: 'Bash', input: { command: 'git status' } }]);
        const decision = await q.options.canUseTool('Bash', { command: 'git status' }, { signal: new AbortController().signal });
        decisions.push(decision);
        yield userMsg([{ tool_use_id: `t${turn}`, type: 'tool_result', content: 'ok', is_error: false }]);
        yield resultMsg(`fin ${turn}`, { sessionId: `S-${turn}` });
      },
    };
  };
  const side = bootSidecar({ query, configPath: cfg, stateFile: state, approvalsFile: s.approvals, agentId: 7 });

  // Turno 1: el grant existe -> allow sin dialog
  side.sendLine(cmd({ id: 'p1', type: 'prompt', message: 'uno' }));
  await waitFor(side, () => decisions.length >= 1);
  assert.equal(decisions[0]?.behavior, 'allow');

  // Revocar (el fichero ya no lleva grant_key) y turno 2: dialog
  fs.writeFileSync(s.approvals, JSON.stringify({ version: 1, agent_id: 7, grants: [] }) + '\n');
  side.sendLine(cmd({ id: 'p2', type: 'prompt', message: 'dos' }));
  const req = await waitFor(side, (e) => e.type === 'approval.request' && decisions.length >= 1);
  assert.ok(req, 'tras la revocación el dialog vuelve');

  side.sendLine(cmd({ id: 'r2', type: 'approval_response', approval_id: req.payload.id, approved: false, option: 'deny' }));
  await waitFor(side, () => decisions.length >= 2);
  assert.equal(decisions.length, 2);
  assert.equal(decisions[1]?.behavior, 'deny');
});
