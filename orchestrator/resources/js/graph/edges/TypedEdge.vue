<script setup>
import { computed } from 'vue';
import { getBezierPath } from '@vue-flow/core';

const props = defineProps({
    id: { type: String, required: true },
    type: { type: String, default: '' },
    sourceX: { type: Number, required: true },
    sourceY: { type: Number, required: true },
    targetX: { type: Number, required: true },
    targetY: { type: Number, required: true },
    sourcePosition: { type: String, default: 'bottom' },
    targetPosition: { type: String, default: 'top' },
    markerStart: { type: String, default: '' },
    markerEnd: { type: String, default: '' },
    style: { type: Object, default: () => ({}) },
    data: { type: Object, default: () => ({}) },
    selected: { type: Boolean, default: false },
    animated: { type: Boolean, default: false },
    updatable: { type: Boolean, default: false },
});

const COLORS = {
    communication: '#2f80ed',
    'knowledge-base': '#27ae60',
    'mcp-server': '#8e44ad',
    'fs-folder': '#f2994a',
};

const path = computed(() => getBezierPath({
    sourceX: props.sourceX,
    sourceY: props.sourceY,
    targetX: props.targetX,
    targetY: props.targetY,
    sourcePosition: props.sourcePosition,
    targetPosition: props.targetPosition,
})[0]);

const mode = computed(() => (props.type === 'fs-folder' ? props.data?.mode : null));

const stroke = computed(() => COLORS[props.type] ?? '#94a3b8');

const dasharray = computed(() => {
    if (props.type === 'fs-folder') {
        if (mode.value === 'disabled') return '4 5';
        if (mode.value === 'read_only') return '10 6';
    }
    return null;
});

const opacity = computed(() => (props.type === 'fs-folder' && mode.value === 'disabled' ? 0.45 : 1));

const className = computed(() => `agent-edge__path agent-edge__path--${props.type}`);
</script>

<template>
    <path
        :id="'edge-' + id"
        :d="path"
        fill="none"
        :class="className"
        :style="{
            stroke: selected ? '#0d6efd' : stroke,
            strokeWidth: selected ? 3 : 2,
            strokeDasharray: dasharray || undefined,
            opacity: opacity,
            strokeLinecap: 'round',
            transition: 'stroke 0.15s, opacity 0.15s',
        }"
        :marker-end="markerEnd || undefined"
        :marker-start="markerStart || undefined"
        v-bind="$attrs"
    />
</template>
