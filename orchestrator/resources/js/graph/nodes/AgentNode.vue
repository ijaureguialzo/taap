<script setup>
import { Handle } from '@vue-flow/core';

defineOptions({ inheritAttrs: false });

const props = defineProps({
    id: { type: String, required: true },
    selected: { type: Boolean, default: false },
    connectable: { type: [Boolean, Number, String, Function], default: undefined },
    data: { type: Object, default: () => ({}) },
});
</script>

<template>
    <div class="graph-node graph-node--agent" :class="{ 'graph-node--selected': selected }">
        <Handle type="target" position="top" :connectable="connectable" />
        <div class="graph-node__accent">
            <i class="bi bi-robot"></i>
        </div>
        <div class="graph-node__body">
            <div class="graph-node__title">{{ data.label }}</div>
            <div class="graph-node__meta">
                <span>{{ data.runtime }}</span><template v-if="data.model_name"> · {{ data.model_name }}</template>
            </div>
            <div class="graph-node__status" :class="`graph-node__status--${data.status}`">
                <i :class="`bi bi-${data.statusIcon ?? 'pause-circle'}`"></i>
                <span class="graph-node__status-label">{{ data.statusLabel ?? data.status }}</span>
            </div>
        </div>
        <Handle type="source" position="bottom" :connectable="connectable" />
    </div>
</template>
