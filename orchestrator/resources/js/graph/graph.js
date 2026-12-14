// Monta el lienzo del grafo (agent-graph, design D1) dentro del HTML de la
// página Livewire: un `<div data-agent-graph>` por página; el componente Vue
// se crea cuando Livewire está inicializado (`livewire:initialized` en la
// carga y `livewire:navigated` en la navegación SPA) y se destruye cuando su
// nodo sale del DOM (al navegar fuera).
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
    if (el.__taapGraphApp) return; // ya montado (doble llamada)
    const root = el.closest('[wire\\:id]');
    if (!root || typeof root.$wire !== 'object') return; // Livewire aún no inicializa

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

    const app = createApp(AgentGraph, { payload, canWrite, wire: root.$wire, i18n });
    app.mount(el);
    el.__taapGraphApp = app;
    mountedApps.push({ app, el });
}

function initGraphs() {
    prune();
    document.querySelectorAll('[data-agent-graph]').forEach(mountGraph);
}

// Llamado en cada evento de navegación/inicialización; el mount espera a
// que el root del componente tenga `$wire` (Livewire podría estar aún
// inicializando): el mount es idempotente y se reintenta en bucle.
function scheduleInit() {
    initGraphs();
    let tries = 0;
    const timer = setInterval(() => {
        tries++;
        const pending = [...document.querySelectorAll('[data-agent-graph]')].some(
            (el) => !el.__taapGraphApp && el.closest('[wire\\:id]')?.$wire != null,
        );
        if (!pending || tries > 30) {
            clearInterval(timer);
            return;
        }
        initGraphs();
    }, 150);
}

window.addEventListener('livewire:initialized', scheduleInit);
window.addEventListener('livewire:navigated', scheduleInit);
window.addEventListener('DOMContentLoaded', scheduleInit);
