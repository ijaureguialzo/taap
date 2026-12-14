@php
    $i18n = [
        'title' => __('graph.title'),
        'panel_title' => __('graph.panel_title'),
        'search_placeholder' => __('graph.search_placeholder'),
        'filter_placeholder' => __('graph.filter_placeholder'),
        'filter_all' => __('graph.filter_all'),
        'filter_agent' => __('graph.filter_agent'),
        'filter_kb' => __('graph.filter_kb'),
        'filter_mcp' => __('graph.filter_mcp'),
        'filter_fs' => __('graph.filter_fs'),
        'reset_layout' => __('graph.reset_layout'),
        'layout_saved' => __('graph.layout_saved'),
        'communication_section' => __('graph.communication_section'),
        'knowledge_bases_section' => __('graph.knowledge_bases_section'),
        'mcp_section' => __('graph.mcp_section'),
        'fs_section' => __('graph.fs_section'),
        'connected_agents' => __('graph.connected_agents'),
        'edge_title' => __('graph.edge_title'),
        'connect' => __('graph.connect'),
        'disconnect' => __('graph.disconnect'),
        'remove' => __('graph.remove'),
        'add' => __('graph.add'),
        'no_other_agents' => __('graph.no_other_agents'),
        'no_kbs' => __('graph.no_kbs'),
        'no_mcps' => __('graph.no_mcps'),
        'no_fs' => __('graph.no_fs'),
        'no_connections' => __('graph.no_connections'),
        'empty_panel' => __('graph.empty_panel'),
        'mode_read_write' => __('graph.mode_read_write'),
        'mode_read_only' => __('graph.mode_read_only'),
        'mode_disabled' => __('graph.mode_disabled'),
        'fs_path_ph' => __('graph.fs_path_ph'),
        'fs_root' => __('graph.fs_root'),
        'disabled' => __('graph.disabled'),
    ];
@endphp
<div class="graph-page" data-agent-graph-root>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h3 mb-0"><x-icon name="diagram-2" class="me-2" />{{ __('graph.title') }}</h1>
        <span class="text-muted small">{{ __('graph.subtitle') }}</span>
    </div>

    {{-- El lienzo (Vue) se monta aquí; wire:ignore para que Livewire no
         re-renderice el nodo en cada interacción del panel. --}}
    <div wire:ignore data-agent-graph data-can-write="1"
         data-payload='{{ json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) }}'
         data-i18n='{{ json_encode($i18n, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) }}'
         class="agent-graph-mount"></div>
</div>
