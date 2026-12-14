// Monta el lienzo del grafo (agent-graph, design D1) dentro del HTML de la
// página Livewire: un `<div data-agent-graph>` por página; el componente Vue
// se crea en `livewire:navigated` (el swap de SPA crea DOM nuevo) y se
// destruye cuando su nodo desaparece (al navegar fuera).
import { createApp } from 'vue';
import AgentGraph from './AgentGraph.vue';

const mountedApps = []; // [{ app, el }]

function prune() {
    for (let i = mountedApps.length - 1; i >= 0; i--) {
        const { app, el } = mountedApps[i];
        if (!el.isConnected) {
            mountedApps.splice(i, 1);
            try {
                app.unmount();
            } catch (e) {
                // silencioso: el elemento ya no está en el árbol
            }
        }
    }
}

function mountGraph(el) {
    if (el.__taapGraphApp) {
        return; // ya montado (p. ej. doble llamada de livewire:navigated)
    }
    let payload = {};
    try {
        payload = JSON.parse(el.getAttribute('data-payload') || '{}');
    } catch (e) {
        payload = {};
    }
    let i18n = {};
    try {
        i18n = JSON.parse(el.getAttribute('data-i18n') || '{}');
    } catch (e) {
        i18n = {};
    }
    const canWrite = el.getAttribute('data-can-write') !== '0';
    const root = el.closest('[wire\\:id]');
    const wire = root ? root.$wire : null;

    const app = createApp(AgentGraph, { payload, canWrite, wire, i18n });
    app.mount(el);
    el.__taapGraphApp = app;
    mountedApps.push({ app, el });
}

function initGraphs() {
    prune();
    document.querySelectorAll('[data-agent-graph]').forEach(mountGraph);
}

window.addEventListener('livewire:navigated', initGraphs);

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initGraphs);
} else {
    initGraphs();
}
