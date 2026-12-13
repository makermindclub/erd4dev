@php
    $hasDefaultSlot = isset($node) && $node->isNotEmpty();
@endphp

<div x-data="{!! $xData($hasDefaultSlot) !!}"
    @if($wireIgnore) wire:ignore @endif
    {{ $attributes->class(['flow-container']) }}>
    @if($hasDefaultSlot)
        <template id="wireflow-node-default">{{ $node }}</template>
    @endif
    @foreach($nodeTypes as $type => $component)
        <template id="wireflow-node-{{ $type }}">
            <x-dynamic-component :component="$component" />
        </template>
    @endforeach

    <div x-data="erdRenderBatches" data-erd-batch-size="{{ max(0, (int) config('erd.node_render_batch_size', 2)) }}"
        :data-erd-rendering="rendering" :aria-busy="rendering" style="height: 100%">
        <div x-flow-viewport>
            <template x-for="node in visibleNodes" :key="node.id">
                <div x-flow-node="node"></div>
            </template>
        </div>
        <div x-show="rendering" x-cloak role="status" aria-live="polite"
            class="erd-render-progress">
            Loading diagram… <span x-text="Math.min(visibleCount, nodes.length)"></span>/<span x-text="nodes.length"></span>
        </div>
    </div>
    {{ $slot }}
</div>
