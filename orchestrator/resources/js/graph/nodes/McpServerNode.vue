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
    <div class="graph-node graph-node--mcp" :class="{ 'graph-node--selected': selected }">
        <Handle type="target" position="top" :connectable="connectable" />
        <div class="graph-node__accent"><i class="bi bi-plug"></i></div>
        <div class="graph-node__body">
            <div class="graph-node__title">{{ data.label }}</div>
            <div class="graph-node__meta">
                <i v-if="data.transport === 'stdio'" class="bi bi-terminal-fill"></i>
                <i v-else class="bi bi-globe2"></i>
                {{ data.transport }}
                <span v-if="data.enabled === false" class="graph-node__badge">{{ data.disabledLabel ?? 'disabled' }}</span>
            </div>
        </div>
        <Handle type="source" position="bottom" :connectable="connectable" />
    </div>
</template>
