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
    <div class="graph-node graph-node--kb" :class="{ 'graph-node--selected': selected }">
        <Handle type="target" position="top" :connectable="connectable" />
        <div class="graph-node__accent"><i class="bi bi-book"></i></div>
        <div class="graph-node__body">
            <div class="graph-node__title">{{ data.label }}</div>
            <div class="graph-node__meta">{{ data.description }}</div>
        </div>
        <Handle type="source" position="bottom" :connectable="connectable" />
    </div>
</template>
