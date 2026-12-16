<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { VueFlow, MarkerType, applyNodeChanges, applyEdgeChanges } from '@vue-flow/core';
import AgentNode from './nodes/AgentNode.vue';
import KnowledgeBaseNode from './nodes/KnowledgeBaseNode.vue';
import McpServerNode from './nodes/McpServerNode.vue';
import FsFolderNode from './nodes/FsFolderNode.vue';
import TypedEdge from './edges/TypedEdge.vue';

const props = defineProps({
    /** Payload del servidor: {nodes, edges, layout, can_write, status_map} */
    payload: { type: Object, default: () => ({}) },
    canWrite: { type: Boolean, default: true },
    /** $wire del componente Livewire root (null si no hay contexto) */
    wire: { type: Object, default: null },
    /** Textos de UI (i18n inyectado por el blade) */
    i18n: { type: Object, default: () => ({}) },
});

const t = (key) => props.i18n?.[key] ?? '';

const flowRef = ref(null);

function fitView() { flowRef.value?.fitView(); }
function zoomIn() { flowRef.value?.zoomIn(); }
function zoomOut() { flowRef.value?.zoomOut(); }

/* ───────────────────────── estado ───────────────────────── */

const fullNodes = ref([]);
const fullEdges = ref([]);
const search = ref('');
const typeFilter = ref('all');
const selectedNodeId = ref(null);
const selectedEdgeId = ref(null);
const errorMsg = ref('');
const busy = ref(false);
const savedAt = ref(null);

const nodeTypes = {
    agent: AgentNode,
    'knowledge-base': KnowledgeBaseNode,
    'mcp-server': McpServerNode,
    'fs-folder': FsFolderNode,
};
const edgeTypes = {
    communication: TypedEdge,
    'knowledge-base': TypedEdge,
    'mcp-server': TypedEdge,
    'fs-folder': TypedEdge,
};

const layout = ref({});

/* ───────────────────── construcción ───────────────────── */

function autoPosition(type, index) {
    const rowY = { agent: 40, 'knowledge-base': 320, 'mcp-server': 600, 'fs-folder': 880 };
    const column = index % 4;
    const rowOffset = Math.floor(index / 4);
    return { x: 40 + column * 290, y: (rowY[type] ?? 40) + rowOffset * 250 };
}

function statusInfo(status, map) {
    const info = (map ?? {})[status];
    if (!info) return { value: status, icon: 'pause-circle', label: status ?? '' };
    return { value: status, icon: info.icon, label: info.label };
}

function buildNodes(p) {
    const map = p.status_map ?? {};
    const layoutMap = p.layout ?? {};
    const counters = {};
    return (p.nodes ?? []).map((n) => {
        const idx = (counters[n.type] = (counters[n.type] ?? 0) + 1) - 1;
        const pos = layoutMap[n.id] ?? autoPosition(n.type, idx);
        const s = n.type === 'agent' ? statusInfo(n.status, map) : null;
        const data = {
            label: n.label,
            runtime: n.runtime,
            description: n.description,
            model_name: n.model_name,
            status: n.status ?? null,
            statusIcon: s?.icon ?? null,
            statusLabel: s?.label ?? '',
            knowledge_base_id: n.knowledge_base_id,
            mcp_server_id: n.mcp_server_id,
            transport: n.transport,
            enabled: n.enabled,
            path: n.path,
            agentId: n.agent_id,
            agent_id: n.agent_id,
        };
        return {
            id: n.id,
            type: n.type,
            position: { x: pos.x, y: pos.y },
            computedPosition: { z: 0, x: pos.x, y: pos.y },
            data,
            label: n.label,
            connectable: true,
            hidden: false,
            width: 210,
        };
    });
}

function buildEdges(p) {
    return (p.edges ?? []).map((e) => ({
        id: e.id,
        source: e.source,
        target: e.target,
        type: e.type,
        data: {
            type: e.type,
            mode: e.mode ?? null,
            agent_id: e.agent_id ?? null,
            peer_agent_id: e.peer_agent_id ?? null,
            knowledge_base_id: e.knowledge_base_id ?? null,
            mcp_server_id: e.mcp_server_id ?? null,
            path: e.path ?? null,
            editable: e.editable !== false,
        },
        markerEnd: e.type === 'communication' ? MarkerType.ArrowClosed : MarkerType.Arrow,
        selected: false,
        hidden: false,
        animated: false,
        updatable: false,
        style: {},
    }));
}

function rebuild(p) {
    layout.value = p.layout ?? {};
    const prevSelectedNode = selectedNodeId.value;
    const prevSelectedEdge = selectedEdgeId.value;
    fullNodes.value = buildNodes(p);
    fullEdges.value = buildEdges(p);
    applyFilter();
    // Conservar la selección si el nodo/arista sigue existiendo tras la mutación.
    if (!fullNodes.value.some((n) => n.id === prevSelectedNode)) {
        selectedNodeId.value = null;
    } else {
        selectedNodeId.value = prevSelectedNode;
    }
    if (!fullEdges.value.some((e) => e.id === prevSelectedEdge)) {
        selectedEdgeId.value = null;
    } else {
        selectedEdgeId.value = prevSelectedEdge;
    }
    syncSubscriptions();
}

function applyPayload(p) {
    if (!p) return;
    rebuild(p);
}

/* ───────────────── filtro / búsqueda ───────────────── */

function matchesNode(n) {
    const q = search.value.trim().toLowerCase();
    const typeOk = typeFilter.value === 'all' || n.type === typeFilter.value;
    const textOk = q === '' || (n.label ?? '').toLowerCase().includes(q);
    return typeOk && textOk;
}

function applyFilter() {
    // Filtro/búsqueda: los nodos no coincidentes se atenúan (siguen en el
    // lienzo; solo se pierde la interacción) y las aristas se ocultan solo
    // si NINGÚN extremo coincide — así «Bases de conocimiento» muestra las
    // KB y sus aristas (spec agent-graph).
    fullNodes.value = fullNodes.value.map((n) => {
        const match = matchesNode(n);
        return {
            ...n,
            style: {
                ...(n.style ?? {}),
                opacity: match ? 1 : 0.14,
                filter: match ? 'none' : 'grayscale(0.9)',
                pointerEvents: match ? 'auto' : 'none',
                transition: 'opacity 0.18s ease, filter 0.18s ease',
            },
            selected: n.selected ? match : false,
        };
    });
    const visibleIds = new Set(fullNodes.value.filter((n) => (n.style?.opacity ?? 1) === 1).map((n) => n.id));
    fullEdges.value = fullEdges.value.map((e) => {
        const both = visibleIds.has(e.source) && visibleIds.has(e.target);
        return {
            ...e,
            hidden: !visibleIds.has(e.source) && !visibleIds.has(e.target),
            style: {
                ...(e.style ?? {}),
                opacity: both ? 1 : 0.35,
                transition: 'opacity 0.18s ease',
            },
        };
    });
    fullNodes.value = [...fullNodes.value];
    fullEdges.value = [...fullEdges.value];
    if (selectedNodeId.value) {
        const node = fullNodes.value.find((n) => n.id === selectedNodeId.value);
        if (!node || (node.style?.opacity ?? 1) < 1) selectedNodeId.value = null;
    }
}

watch([search, typeFilter], () => applyFilter());

/* ───────────── derivaciones ───────────── */

const nodeMap = computed(() => {
    const m = {};
    for (const n of fullNodes.value) m[n.id] = n;
    return m;
});

const selectedNode = computed(() => (selectedNodeId.value ? nodeMap.value[selectedNodeId.value] ?? null : null));

const selectedEdge = computed(() => (selectedEdgeId.value ? fullEdges.value.find((e) => e.id === selectedEdgeId.value) ?? null : null));

const agentNodes = computed(() => fullNodes.value.filter((n) => n.type === 'agent'));
const kbNodes = computed(() => fullNodes.value.filter((n) => n.type === 'knowledge-base'));
const mcpNodes = computed(() => fullNodes.value.filter((n) => n.type === 'mcp-server'));
const fsNodes = computed(() => fullNodes.value.filter((n) => n.type === 'fs-folder'));

function isConnected(agentNode, otherNode) {
    const a = `agent:${agentNode.data.agentId}`;
    return fullEdges.value.some((e) => (e.source === a && e.target === otherNode.id) || (e.target === a && e.source === otherNode.id));
}

function fsEdgesOf(agentNode) {
    const a = `agent:${agentNode.data.agentId}`;
    return fullEdges.value.filter((e) => e.type === 'fs-folder' && (e.source === a || e.target === a));
}

function edgesOfFsNode(fsNode) {
    return fullEdges.value.filter((e) => e.type === 'fs-folder' && (e.target === fsNode.id || e.source === fsNode.id));
}

function agentsConnectedTo(node) {
    const type = node.type === 'knowledge-base' ? 'knowledge-base' : 'mcp-server';
    return agentNodes.value.filter((agentNode) => {
        const a = `agent:${agentNode.data.agentId}`;
        return fullEdges.value.some((e) => e.type === type && ((e.source === a && e.target === node.id) || (e.target === a && e.source === node.id)));
    });
}

function agentFromEdge(edge) {
    const a = fullNodes.value.find((n) => n.type === 'agent' && (`agent:${n.data.agentId}` === edge.source || `agent:${n.data.agentId}` === edge.target));
    return a ?? null;
}

function edgeSummary() {
    if (!selectedEdge.value) return '';
    const src = nodeMap.value[selectedEdge.value.source];
    const tgt = nodeMap.value[selectedEdge.value.target];
    return `${src?.label ?? selectedEdge.value.source} → ${tgt?.label ?? selectedEdge.value.target}`;
}

/* ───── Livewire ───── */

async function callWire(method, ...params) {
    if (!props.wire) return { ok: false, error: 'Sin sesión Livewire.', payload: props.payload };
    try {
        return await props.wire.call(method, ...params);
    } catch (e) {
        return { ok: false, error: e?.message ?? 'Error al procesar la acción.', payload: null };
    }
}

function applyResult(res) {
    if (!res) return;
    if (res.ok === false) {
        errorMsg.value = res.error ?? 'Error';
        if (res.payload) applyPayload(res.payload);
        return;
    }
    errorMsg.value = '';
    applyPayload(res.payload ?? res);
}

async function doConnectEdge(sourceId, targetId) {
    if (busy.value || !props.canWrite) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const res = await callWire('connectEdge', sourceId, targetId);
        applyResult(res);
    } catch (e) {
        errorMsg.value = e?.message ?? 'Error';
    } finally {
        busy.value = false;
    }
}

async function doDisconnectEdge(sourceId, targetId) {
    if (busy.value || !props.canWrite) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const res = await callWire('disconnectEdge', sourceId, targetId);
        applyResult(res);
    } catch (e) {
        errorMsg.value = e?.message ?? 'Error';
    } finally {
        busy.value = false;
    }
}

async function doToggleKB(agentNode, kbNode) {
    if (busy.value || !props.canWrite) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const res = await callWire('toggleKnowledgeBase', agentNode.data.agentId, kbNode.data.knowledge_base_id);
        applyResult(res);
    } catch (e) {
        errorMsg.value = e?.message ?? 'Error';
    } finally {
        busy.value = false;
    }
}

async function doToggleMCP(agentNode, mcpNode) {
    if (busy.value || !props.canWrite) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const res = await callWire('toggleMcpServer', agentNode.data.agentId, mcpNode.data.mcp_server_id);
        applyResult(res);
    } catch (e) {
        errorMsg.value = e?.message ?? 'Error';
    } finally {
        busy.value = false;
    }
}

async function doToggleCommunication(agentNode, peerNode) {
    if (busy.value || !props.canWrite) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const res = await callWire('toggleCommunication', agentNode.data.agentId, peerNode.data.agentId);
        applyResult(res);
    } catch (e) {
        errorMsg.value = e?.message ?? 'Error';
    } finally {
        busy.value = false;
    }
}

/* ───── FS (panel de agente) ───── */

const fsBrowse = ref('/');
const fsEntries = ref([]);
const newFsPath = ref('');
const newFsMode = ref('read_write');

async function loadFsEntries(dir) {
    const res = await callWire('fsBrowseEntries', dir ?? fsBrowse.value);
    if (res?.ok) {
        fsEntries.value = res.entries ?? [];
        fsBrowse.value = res.path ?? dir ?? '/';
    } else {
        // Silencioso: el FS puede no estar disponible en este entorno
        // (la ruta del picker queda vacía; el error solo aparece si el
        // usuario lo escribe y lo intenta guardar).
        fsEntries.value = [];
    }
}

async function addFsMount(agentNode) {
    if (busy.value || !props.canWrite) return;
    const path = (newFsPath.value || '').trim();
    if (!path) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const res = await callWire('addFsMount', agentNode.data.agentId, path, newFsMode.value);
        if (res?.ok) newFsPath.value = '';
        applyResult(res);
    } catch (e) {
        errorMsg.value = e?.message ?? 'Error';
    } finally {
        busy.value = false;
    }
}

async function removeFsMount(agentNode, path) {
    if (busy.value || !props.canWrite) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const res = await callWire('removeFsMount', agentNode.data.agentId, path);
        applyResult(res);
    } catch (e) {
        errorMsg.value = e?.message ?? 'Error';
    } finally {
        busy.value = false;
    }
}

async function updateFsMode(agentNode, path, mode) {
    if (busy.value || !props.canWrite) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const res = await callWire('updateFsMode', agentNode.data.agentId, path, mode);
        applyResult(res);
    } catch (e) {
        errorMsg.value = e?.message ?? 'Error';
    } finally {
        busy.value = false;
    }
}

/* ───── layout persist/reset ───── */

let persistTimer = null;
const layoutStatus = ref('');

function currentLayout() {
    const layoutMap = {};
    for (const n of fullNodes.value) {
        layoutMap[n.id] = { x: Math.round(n.position.x), y: Math.round(n.position.y) };
    }
    return layoutMap;
}

function schedulePersist() {
    if (!props.wire || !props.canWrite) return;
    clearTimeout(persistTimer);
    persistTimer = setTimeout(async () => {
        try {
            const res = await callWire('persistLayout', currentLayout());
            if (res && res.ok !== false) layoutStatus.value = t('layout_saved');
        } catch (e) {
            // El layout es secundario: el error se muestra en la siguiente acción
        }
    }, 300);
}

async function resetLayout() {
    if (busy.value || !props.wire || !props.canWrite) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const res = await callWire('resetLayout');
        layoutStatus.value = '';
        applyResult(res);
    } catch (e) {
        errorMsg.value = e?.message ?? 'Error';
    } finally {
        busy.value = false;
    }
}

/* ───── eventos de canvas ───── */

function onNodeClick({ node }) {
    if (!node) return;
    selectedNodeId.value = node.id;
    selectedEdgeId.value = null;
    if (node.type === 'agent') {
        loadFsEntries('/');
    }
}

function onEdgeClick({ edge }) {
    if (!edge) return;
    selectedEdgeId.value = edge.id;
    selectedNodeId.value = null;
}

function onPaneClick() {
    selectedNodeId.value = null;
    selectedEdgeId.value = null;
}

function onNodeDragStop() {
    schedulePersist();
}

function syncComputedPosition(nodes) {
    // @vue-flow/core re-parses these mirrored nodes on every change and renders
    // from `computedPosition`. Keep it in sync with `position` so a node dragged to
    // a new spot does not snap back to its previous render position.
    for (const n of nodes) {
        if (!n || !n.position) continue;
        n.computedPosition = { ...(n.computedPosition ?? {}), x: n.position.x, y: n.position.y };
    }
    return nodes;
}

function onNodesChange(changes) {
    // applyNodeChanges muta en sitio; copiamos para propagar al store.
    const next = applyNodeChanges(changes, fullNodes.value.map((n) => ({ ...n, position: { ...n.position }, data: { ...n.data } })));
    fullNodes.value = syncComputedPosition(next);
}

function onEdgesChange(changes) {
    const next = applyEdgeChanges(changes, fullEdges.value.map((e) => ({ ...e, data: { ...e.data } })));
    fullEdges.value = next;
}

function onConnect(connection) {
    doConnectEdge(connection.source, connection.target);
}

function isValidConnection(connection) {
    const source = nodeMap.value[connection.source];
    const target = nodeMap.value[connection.target];
    if (!source || !target) return false;

    // Par admisible: exactamente un agente del otro lado (o dos agentes).
    const types = [source.type, target.type];
    const agentCount = types.filter((t) => t === 'agent').length;
    const allowed = ['agent', 'knowledge-base', 'mcp-server', 'fs-folder'];
    if (!types.every((t) => allowed.includes(t))) return false;
    if (agentCount === 0) return false; // KB→MCP, KB→FS, MCP→FS: inválidos
    return true;
}

async function deleteSelectedEdge() {
    if (!selectedEdge.value) return;
    await doDisconnectEdge(selectedEdge.value.source, selectedEdge.value.target);
    selectedEdgeId.value = null;
}

function handleKeydown(e) {
    const tag = (e.target?.tagName ?? '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
    if ((e.key === 'Delete' || e.key === 'Backspace') && selectedEdge.value) {
        e.preventDefault();
        deleteSelectedEdge();
    }
    if (e.key === 'Escape') {
        selectedNodeId.value = null;
        selectedEdgeId.value = null;
    }
}

/* ───── live status (Reverb) ───── */

const subscriptions = [];

function clearSubscriptions() {
    for (const s of subscriptions) {
        try { s.stop(); } catch (e) { /* noop */ }
    }
    subscriptions.length = 0;
}

function syncSubscriptions() {
    clearSubscriptions();
    if (!window.TaapAgents?.subscribeAgent) return;
    for (const node of fullNodes.value) {
        if (node.type !== 'agent') continue;
        const agentId = node.data.agentId;
        const sub = window.TaapAgents.subscribeAgent(agentId, (payload) => {
            if (!payload || payload.agent_id !== agentId) return;
            if (payload.type !== 'status.change') return;
            const status = payload.payload?.status;
            if (!status) return;
            applyStatusToNode(agentId, status);
        });
        subscriptions.push(sub);
    }
}

function applyStatusToNode(agentId, status) {
    const map = (props.payload ?? {}).status_map ?? {};
    const info = statusInfo(status, map);
    fullNodes.value = fullNodes.value.map((n) => {
        if (n.type === 'agent' && n.data.agentId === agentId) {
            return {
                ...n,
                data: { ...n.data, status: info.value, statusIcon: info.icon, statusLabel: info.label },
            };
        }
        return n;
    });
    fullNodes.value = [...fullNodes.value];
}

/* ───── carga inicial ───── */

rebuild(props.payload ?? {});

window.addEventListener('keydown', handleKeydown);

onBeforeUnmount(() => {
    clearSubscriptions();
    clearTimeout(persistTimer);
    window.removeEventListener('keydown', handleKeydown);
});
</script>

<template>
    <div class="agent-graph">
        <!-- Barra superior -->
        <div class="agent-graph__toolbar">
            <label class="agent-graph__search">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input type="search" v-model="search" :placeholder="t('search_placeholder')" class="agent-graph__search-input" />
            </label>
            <select v-model="typeFilter" class="agent-graph__filter" :aria-label="t('filter_placeholder')">
                <option value="all">{{ t('filter_all') }}</option>
                <option value="agent">{{ t('filter_agent') }}</option>
                <option value="knowledge-base">{{ t('filter_kb') }}</option>
                <option value="mcp-server">{{ t('filter_mcp') }}</option>
                <option value="fs-folder">{{ t('filter_fs') }}</option>
            </select>
            <div class="agent-graph__actions">
                <button type="button" class="btn btn-sm btn-outline-secondary" :title="t('reset_layout')" @click="resetLayout">
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> <span class="d-none d-md-inline">{{ t('reset_layout') }}</span>
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" title="Fit view" @click="fitView()">
                    <i class="bi bi-fullscreen" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" title="Zoom in" @click="zoomIn()">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" title="Zoom out" @click="zoomOut()">
                    <i class="bi bi-dash-lg" aria-hidden="true"></i>
                </button>
            </div>
        </div>
        <div v-if="errorMsg" class="alert alert-danger alert-dismissible agent-graph__alert" role="alert">
            {{ errorMsg }}
            <button type="button" class="btn-close" aria-label="Close" @click="errorMsg = ''"></button>
        </div>

        <div class="agent-graph__body">
            <!-- Canvas -->
            <div class="agent-graph__canvas">
                <VueFlow
                    ref="flowRef"
                    :nodes="fullNodes"
                    :edges="fullEdges"
                    :node-types="nodeTypes"
                    :edge-types="edgeTypes"
                    :is-valid-connection="isValidConnection"
                    :delete-key-code="null"
                    :pan-on-drag="true"
                    :fit-view-on-init="true"
                    :min-zoom="0.2"
                    :max-zoom="2.5"
                    @nodes-change="onNodesChange"
                    @edges-change="onEdgesChange"
                    @node-click="onNodeClick"
                    @edge-click="onEdgeClick"
                    @connect="onConnect"
                    @node-drag-stop="onNodeDragStop"
                    @pane-click="onPaneClick"
                >
                    <template #zoom-pane>
                        <div class="agent-graph__background" aria-hidden="true"></div>
                    </template>
                </VueFlow>
            </div>

            <!-- Panel lateral -->
            <aside class="agent-graph__panel" :aria-label="t('panel_title')">
                <div class="agent-graph__panel-header">
                    <i class="bi bi-info-circle" aria-hidden="true"></i>
                    <span>{{ t('panel_title') }}</span>
                </div>

                <!-- Nodo: agente -->
                <template v-if="selectedNode && selectedNode.type === 'agent'">
                    <div class="agent-graph__panel-section">
                        <div class="agent-graph__panel-title">{{ selectedNode.label }}</div>
                        <div class="agent-graph__panel-meta">
                            <span class="badge text-bg-secondary">{{ selectedNode.data.runtime }}</span>
                            <span v-if="selectedNode.data.model_name" class="badge text-bg-light">{{ selectedNode.data.model_name }}</span>
                        </div>
                        <div class="graph-node__status agent-graph__panel-status" :class="`graph-node__status--${selectedNode.data.status}`">
                            <i :class="`bi bi-${selectedNode.data.statusIcon ?? 'pause-circle'}`" aria-hidden="true"></i>
                            <span>{{ selectedNode.data.statusLabel ?? selectedNode.data.status }}</span>
                        </div>
                        <p v-if="selectedNode.data.description" class="agent-graph__panel-desc">{{ selectedNode.data.description }}</p>

                        <div class="agent-graph__panel-subheader">{{ t('communication_section') }}</div>
                        <div class="agent-graph__panel-list">
                            <div v-for="peer in agentNodes.filter(n => n.data.agentId !== selectedNode.data.agentId)" :key="peer.id"
                                 class="agent-graph__panel-row">
                                <span class="agent-graph__panel-row-icon"><i class="bi bi-robot" aria-hidden="true"></i></span>
                                <span class="agent-graph__panel-row-label">{{ peer.label }}</span>
                                <button type="button"
                                        class="btn btn-sm"
                                        :class="isConnected(selectedNode, peer) ? 'btn-outline-danger' : 'btn-outline-primary'"
                                        :disabled="!props.canWrite"
                                        :title="isConnected(selectedNode, peer) ? t('disconnect') : t('connect')"
                                        @click="doToggleCommunication(selectedNode, peer)">
                                    {{ isConnected(selectedNode, peer) ? t('disconnect') : t('connect') }}
                                </button>
                            </div>
                            <div v-if="!agentNodes.some(n => n.data.agentId !== selectedNode.data.agentId)" class="text-muted small">{{ t('no_other_agents') }}</div>
                        </div>

                        <div class="agent-graph__panel-subheader">{{ t('knowledge_bases_section') }}</div>
                        <div class="agent-graph__panel-list">
                            <div v-for="kb in kbNodes" :key="kb.id" class="agent-graph__panel-row">
                                <span class="agent-graph__panel-row-icon"><i class="bi bi-book" aria-hidden="true"></i></span>
                                <span class="agent-graph__panel-row-label">{{ kb.label }}</span>
                                <button type="button"
                                        class="btn btn-sm"
                                        :class="isConnected(selectedNode, kb) ? 'btn-outline-danger' : 'btn-outline-primary'"
                                        :disabled="!props.canWrite"
                                        @click="doToggleKB(selectedNode, kb)">
                                    {{ isConnected(selectedNode, kb) ? t('disconnect') : t('connect') }}
                                </button>
                            </div>
                            <div v-if="!kbNodes.length" class="text-muted small">{{ t('no_kbs') }}</div>
                        </div>

                        <div class="agent-graph__panel-subheader">{{ t('mcp_section') }}</div>
                        <div class="agent-graph__panel-list">
                            <div v-for="mcp in mcpNodes" :key="mcp.id" class="agent-graph__panel-row">
                                <span class="agent-graph__panel-row-icon"><i class="bi bi-plug" aria-hidden="true"></i></span>
                                <span class="agent-graph__panel-row-label">
                                    {{ mcp.label }} <small class="text-muted">({{ mcp.data.transport }})</small>
                                </span>
                                <button type="button"
                                        class="btn btn-sm"
                                        :class="isConnected(selectedNode, mcp) ? 'btn-outline-danger' : 'btn-outline-primary'"
                                        :disabled="!props.canWrite"
                                        @click="doToggleMCP(selectedNode, mcp)">
                                    {{ isConnected(selectedNode, mcp) ? t('disconnect') : t('connect') }}
                                </button>
                            </div>
                            <div v-if="!mcpNodes.length" class="text-muted small">{{ t('no_mcps') }}</div>
                        </div>

                        <div class="agent-graph__panel-subheader">{{ t('fs_section') }}</div>
                        <div class="agent-graph__panel-list">
                            <div v-for="edge in fsEdgesOf(selectedNode)" :key="edge.id" class="agent-graph__panel-row agent-graph__panel-row--fs">
                                <span class="agent-graph__panel-row-icon"><i class="bi bi-folder2" aria-hidden="true"></i></span>
                                <span class="agent-graph__panel-row-label"><code>{{ edge.data.path }}</code></span>
                                <select class="form-select form-select-sm agent-graph__panel-mode"
                                        :value="edge.data.mode"
                                        :disabled="!props.canWrite"
                                        @change="updateFsMode(selectedNode, edge.data.path, $event.target.value)">
                                    <option value="read_write">{{ t('mode_read_write') }}</option>
                                    <option value="read_only">{{ t('mode_read_only') }}</option>
                                    <option value="disabled">{{ t('mode_disabled') }}</option>
                                </select>
                                <button type="button" class="btn btn-sm btn-outline-danger" :disabled="!props.canWrite"
                                        :title="t('remove')"
                                        @click="removeFsMount(selectedNode, edge.data.path)">
                                    <i class="bi bi-trash3" aria-hidden="true"></i>
                                </button>
                            </div>
                            <div v-if="!fsEdgesOf(selectedNode).length" class="text-muted small">{{ t('no_fs') }}</div>
                        </div>

                        <!-- Picker FS -->
                        <div class="agent-graph__fs-picker">
                            <div class="agent-graph__fs-picker-bar">
                                <button type="button" class="btn btn-sm btn-outline-secondary" :title="t('fs_root')" @click="loadFsEntries('/')">/</button>
                                <code class="agent-graph__fs-current">{{ fsBrowse }}</code>
                            </div>
                            <ul v-if="fsEntries.length" class="agent-graph__fs-entries">
                                <li v-for="entry in fsEntries" :key="entry.name">
                                    <button type="button" class="btn btn-link btn-sm agent-graph__fs-entry"
                                            @click="newFsPath = fsBrowse === '/' ? '/' + entry.name : fsBrowse + '/' + entry.name; loadFsEntries(newFsPath)">
                                        <i class="bi bi-folder2" aria-hidden="true"></i> {{ entry.name }}
                                    </button>
                                </li>
                            </ul>
                            <div class="agent-graph__fs-add">
                                <input v-model="newFsPath" type="text" class="form-control form-control-sm"
                                       :placeholder="t('fs_path_ph')" @keydown.enter="addFsMount(selectedNode)">
                                <select v-model="newFsMode" class="form-select form-select-sm" aria-label="FS mode">
                                    <option value="read_write">{{ t('mode_read_write') }}</option>
                                    <option value="read_only">{{ t('mode_read_only') }}</option>
                                    <option value="disabled">{{ t('mode_disabled') }}</option>
                                </select>
                                <button type="button" class="btn btn-primary btn-sm" :disabled="busy || !props.canWrite" @click="addFsMount(selectedNode)">
                                    <i class="bi bi-plus-lg" aria-hidden="true"></i> {{ t('add') }}
                                </button>
                            </div>
                        </div>
                    </div>
                </template>

                <!-- Nodo: KB -->
                <template v-else-if="selectedNode && selectedNode.type === 'knowledge-base'">
                    <div class="agent-graph__panel-section">
                        <div class="agent-graph__panel-title">{{ selectedNode.label }}</div>
                        <p v-if="selectedNode.data.description" class="agent-graph__panel-desc">{{ selectedNode.data.description }}</p>
                        <div class="agent-graph__panel-subheader">{{ t('connected_agents') }}</div>
                        <div class="agent-graph__panel-list">
                            <div v-for="agentNode in agentsConnectedTo(selectedNode)" :key="agentNode.id" class="agent-graph__panel-row">
                                <span class="agent-graph__panel-row-icon"><i class="bi bi-robot" aria-hidden="true"></i></span>
                                <span class="agent-graph__panel-row-label">{{ agentNode.label }}</span>
                                <button type="button" class="btn btn-sm btn-outline-danger" :disabled="!props.canWrite" @click="doToggleKB(agentNode, selectedNode)">
                                    {{ t('remove') }}
                                </button>
                            </div>
                            <div v-if="!agentsConnectedTo(selectedNode).length" class="text-muted small">{{ t('no_connections') }}</div>
                        </div>
                    </div>
                </template>

                <!-- Nodo: MCP -->
                <template v-else-if="selectedNode && selectedNode.type === 'mcp-server'">
                    <div class="agent-graph__panel-section">
                        <div class="agent-graph__panel-title">{{ selectedNode.label }}</div>
                        <div class="agent-graph__panel-meta">
                            <span class="badge text-bg-secondary">{{ selectedNode.data.transport }}</span>
                            <span v-if="selectedNode.data.enabled === false" class="badge text-bg-light">{{ t('disabled') }}</span>
                        </div>
                        <div class="agent-graph__panel-subheader">{{ t('connected_agents') }}</div>
                        <div class="agent-graph__panel-list">
                            <div v-for="agentNode in agentsConnectedTo(selectedNode)" :key="agentNode.id" class="agent-graph__panel-row">
                                <span class="agent-graph__panel-row-icon"><i class="bi bi-robot" aria-hidden="true"></i></span>
                                <span class="agent-graph__panel-row-label">{{ agentNode.label }}</span>
                                <button type="button" class="btn btn-sm btn-outline-danger" :disabled="!props.canWrite" @click="doToggleMCP(agentNode, selectedNode)">
                                    {{ t('remove') }}
                                </button>
                            </div>
                            <div v-if="!agentsConnectedTo(selectedNode).length" class="text-muted small">{{ t('no_connections') }}</div>
                        </div>
                    </div>
                </template>

                <!-- Nodo: FS -->
                <template v-else-if="selectedNode && selectedNode.type === 'fs-folder'">
                    <div class="agent-graph__panel-section">
                        <div class="agent-graph__panel-title">{{ selectedNode.label }}</div>
                        <p class="agent-graph__panel-desc"><code>{{ selectedNode.data.path }}</code></p>
                        <div class="agent-graph__panel-subheader">{{ t('connected_agents') }}</div>
                        <div class="agent-graph__panel-list">
                            <div v-for="edge in edgesOfFsNode(selectedNode)" :key="edge.id" class="agent-graph__panel-row">
                                <span class="agent-graph__panel-row-icon"><i class="bi bi-robot" aria-hidden="true"></i></span>
                                <span class="agent-graph__panel-row-label">
                                    {{ agentFromEdge(edge)?.label ?? '?' }}
                                    <small class="text-muted">({{ edge.data.mode }})</small>
                                </span>
                                <button type="button" class="btn btn-sm btn-outline-danger" :disabled="!props.canWrite" @click="doDisconnectEdge(edge.source, edge.target)">
                                    {{ t('remove') }}
                                </button>
                            </div>
                            <div v-if="!edgesOfFsNode(selectedNode).length" class="text-muted small">{{ t('no_connections') }}</div>
                        </div>
                    </div>
                </template>

                <!-- Arista seleccionada -->
                <template v-else-if="selectedEdge">
                    <div class="agent-graph__panel-section">
                        <div class="agent-graph__panel-title">{{ t('edge_title') }}</div>
                        <p class="agent-graph__panel-desc">
                            <span class="badge text-bg-secondary">{{ selectedEdge.type }}</span>
                            {{ edgeSummary() }}
                        </p>
                        <div class="agent-graph__panel-actions">
                            <button type="button" class="btn btn-primary btn-sm" :disabled="!props.canWrite" @click="deleteSelectedEdge">
                                <i class="bi bi-trash3" aria-hidden="true"></i> {{ t('remove') }}
                            </button>
                        </div>
                    </div>
                </template>

                <!-- Estado por defecto -->
                <template v-else>
                    <div class="agent-graph__panel-empty">
                        <i class="bi bi-cursor-fill" aria-hidden="true"></i>
                        <p>{{ t('empty_panel') }}</p>
                    </div>
                </template>

                <div class="agent-graph__panel-footer">
                    <span class="text-muted small">{{ layoutStatus }}</span>
                    <button type="button" class="btn btn-outline-secondary btn-sm" :title="t('reset_layout')" :disabled="!props.canWrite" @click="resetLayout">
                        <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                    </button>
                </div>
            </aside>
        </div>
    </div>
</template>
