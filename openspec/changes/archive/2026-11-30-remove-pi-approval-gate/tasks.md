# Tasks

## 1. Removing the Pi gate: extension, renderer, entrypoint

- [x] 1.1 Delete the Pi approval extension files and update `resources/agents/pi/`: remove `taap-approval.ts`, `taap-fs-policy.ts`, `taap-grants.ts` (keep `taap-web-guard.ts`/`taap-web-guard-core.ts` — not approval-related). Verify with `grep -r "taap-approval\|taap-fs-policy\|taap-grants" orchestrator/resources` returning nothing.
- [x] 1.2 Update `ConfigRenderer::renderPi()`: remove the `TAAP_APPROVE_TIMEOUT`/`TAAP_FS_RW`/`TAAP_FS_RO` exports, the extension copy block (keep `taap-web-guard.ts` copy), and the `/config/agent.env` export tail; remove the copy of `taap-fs-policy.ts`/`taap-grants.ts` to `/data/`. `agents/pi/entrypoint.sh`: remove the `/config/taap-approval.ts` copy branch. Verify with `grep -rn "TAAP_APPROVE\|TAAP_FS_RW\|TAAP_FS_RO\|taap-approval\|taap-fs-policy\|taap-grants" orchestrator/resources orchestrator/app agents/pi` returning nothing and with `php artisan view:cache` or a render test.
- [x] 1.3 Update `PiAdapter::drain()` and `PiAdapter::normalize()`: remove the `extension_ui_request` → `approval.request` normalization branch, the `approvals` session set, and the timeout auto-resolve; remove `resolveApproval` body (keep the method as a defensive no-op so the `AgentRuntimeAdapter` contract stays intact). Verify with `php artisan test --filter=PiRuntime` or a targeted unit test that Pi emits no `approval.request` and no `extension_ui_response` is written.

## 2. Removing the grants system: BD, model, support, UI, API

- [x] 2.1 Create a new migration dropping `agent_approval_grants` (down recreates the table) and delete the original migration `2026_11_29_100000_create_agent_approval_grants_table.php`. Verify with `php artisan migrate:fresh`-style test run (FK/model tests pass) and `php artisan test --filter=Agents` for the UI/API tests that remain.
- [x] 2.2 Delete the dead code: `ApprovalGrants` (support), `AgentApprovalGrant` (model), `Agent::approvalGrants()` relation, and `ApprovalGrants`-based logic in `ChatService` (`persistGrant` + the `always` branch and grant audit calls). Verify with `grep -r "ApprovalGrant\|approvalGrant\|approval-grants\|approvals.json\|persistGrant" orchestrator/app orchestrator/database` returning nothing.
- [x] 2.3 Remove the grants UI: `Detail.php` (grants property, reloadGrants, revokeGrant, audit log) and its `grants` section in `detail.blade.php` + grants translation keys in `lang/*/agents.php`. Remove the API routes/controller methods in `routes/api.php` + `AgentController` (`approvalGrants`/`storeApprovalGrant`/`destroyApprovalGrant`) and grants audit calls. Verify with the UI test (`php artisan test --filter=Detail`) and a manual check of the detail page: no grants card, no grants API.

## 3. Hermes: explicit approvals.mode

- [x] 3.1 Update `renderHermes()` to emit `approvals: mode: "smart"` explicitly in `config.yaml` (verify the YAML shape against the real Hermes container's `/opt/data/config.yaml` — if the gateway expects a different shape, match it). Verify with `php artisan test --filter=ConfigRenderer` or a renderer test that asserts the `approvals` block is present, and by running the render for a Hermes agent and checking the YAML parses.

## 4. Tests and Pi fs-policy integration

- [x] 4.1 Delete the dead Pi tests: `PiAdapterApprovalTimeoutTest`, `PiGrantsNodeTest`, `PiFsPolicyNodeTest`, `ApprovalGrantsTest`, `DetailGrantsTest`, `ApprovalGrantsApiTest`. Verify with `php artisan test --filter=Pi` showing no approval-grants failures.
- [x] 4.2 Rewrite `PiRuntimeFsIntegrationTest` for the new behavior: Pi runs FS commands (rw/ro) without any `approval.request`, and kernel read-only enforcement still applies. Verify with `php artisan test --filter=PiRuntimeFsIntegrationTest` (Docker-dependent) passing.

## 5. Docs

- [x] 5.1 Update `docs/deployment.md`: remove the grants UI/API, timeout and Pi approval extension references; add a short note that Pi has no approval gates (container + FS + egress are the isolation) and that Hermes renders `approvals.mode: smart` explicitly. Verify by re-reading the changed section and checking the links.
- [x] 5.2 Update `docs/deployment.md` (and any other deployment/runtime docs) to reflect the Hermes explicit approvals.mode. Verify with the render test in 3.1 plus a grep of docs for `TAAP_APPROVE`, `approvals.json`, `grants`.

## 6. Validation

- [ ] 6.1 Run the full test suite `php artisan test` (unit + feature). PRs must pass.
- [x] 6.2 Run `openspec validate remove-pi-approval-gate` (and `openspec status --change remove-pi-approval-gate`) and confirm the spec delta (agent-chat) applies cleanly.

## Workflow follow-up

- After implementation and review, archive this change (`openspec archive remove-pi-approval-gate`). Do NOT sync the grants delta from `agent-approval-grants` to main — it is superseded by this change (design D6); decide separately whether to archive/cancel that change.
