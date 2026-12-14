// Normalización de invocaciones exactas (design D2, exact-command-approval-grants 2.1):
// el `grant_key` se deriva de la invocación tal como la emite el sidecar.

import test from 'node:test';
import assert from 'node:assert/strict';

import { canonicalize, displayFor, grantKeyFor, normalizeString } from '../src/normalize.mjs';
import { assistantMsg, cmd, bootSidecar, resultMsg, userMsg, waitFor } from './helpers.mjs';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

test('normalizeString: trim + colapsa whitespace', () => {
  assert.equal(normalizeString('  git   status  '), 'git status');
  assert.equal(normalizeString('git\n  status\t'), 'git status');
  assert.equal(normalizeString('git status'), 'git status');
});

test('canonicalize: strings normalizados, objetos con claves ordenadas', () => {
  assert.deepEqual(canonicalize({ command: 'git  status' }), { command: 'git status' });
  assert.deepEqual(canonicalize({ b: 1, a: 'x  y' }), { a: 'x y', b: 1 });
  assert.deepEqual(canonicalize({ nested: { z: 1, y: 'a  b' } }), { nested: { y: 'a b', z: 1 } });
  assert.deepEqual(canonicalize(['  a  ', 'b']), ['a', 'b']);
  // null se conserva, undefined se omite
  assert.deepEqual(canonicalize({ a: null, b: undefined }), { a: null });
  // numbers/booleans tal cual
  assert.deepEqual(canonicalize({ n: 3, ok: true }), { n: 3, ok: true });
});

test('grant_key: estable ante diferencias de formato', () => {
  assert.equal(
    grantKeyFor('Bash', { command: 'git  status' }),
    grantKeyFor('Bash', { command: 'git status' }),
  );
  assert.notEqual(
    grantKeyFor('Bash', { command: 'git status' }),
    grantKeyFor('Bash', { command: 'git log' }),
  );
  // dos herramientas distintas no colisionan
  assert.notEqual(
    grantKeyFor('Bash', { command: 'ls' }),
    grantKeyFor('Edit', { command: 'ls' }),
  );
});

test('display: Bash -> comando normalizado; resto -> tool + arg útil', () => {
  assert.equal(displayFor('Bash', { command: 'git  status' }), 'git status');
  assert.equal(displayFor('Edit', { file_path: '/workspace/a.py' }), 'Edit: /workspace/a.py');
  assert.equal(displayFor('WebFetch', { url: 'http://x' }), 'WebFetch: http://x');
  assert.equal(displayFor('mcp__fs__read', { pattern: 'a b' }), 'mcp__fs__read: a b');
  // sin arg útil: solo el nombre de la tool
  assert.equal(displayFor('TodoWrite', {}), 'TodoWrite');
  // truncado a ~120 chars (Bash conserva el comando completo; la UI trunca con CSS)
  const long = 'x'.repeat(200);
  assert.ok(displayFor('Bash', { command: long }).length > 120);
  assert.ok(displayFor('Edit', { file_path: long }).length <= 120);
});

test('approval.request: payload lleva grant_key y display estables', async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'taap-grantkey-'));
  const cfg = path.join(dir, 'claude.json');
  const state = path.join(dir, 'session-state.json');

  const query = function (q) {
    return {
      async *[Symbol.asyncIterator]() {
        yield assistantMsg([{ type: 'tool_use', id: 't1', name: 'Bash', input: { command: 'git  status' } }]);
        const decision = await q.options.canUseTool('Bash', { command: 'git  status' }, { signal: new AbortController().signal });
        assert.equal(decision.behavior, 'allow');
        yield userMsg([{ tool_use_id: 't1', type: 'tool_result', content: 'ok', is_error: false }]);
        yield resultMsg('Listo.', { sessionId: 'S-K' });
      },
    };
  };

  const side = bootSidecar({ query, configPath: cfg, stateFile: state });
  side.sendLine(cmd({ id: 'p1', type: 'prompt', message: 'hola' }));

  const req = await waitFor(side, (e) => e.type === 'approval.request');
  assert.equal(
    req.payload.grant_key,
    grantKeyFor('Bash', { command: 'git status' }),
    'git  status y git status producen el mismo grant_key',
  );
  assert.equal(req.payload.display, 'git status');

  // responder una vez (el siguiente test verifica el flujo «siempre»/auto-aprueba)
  side.sendLine(cmd({ id: 'r1', type: 'approval_response', approval_id: req.payload.id, approved: true, option: 'once' }));
  await waitFor(side, (e) => e.type === 'run.end');
});
