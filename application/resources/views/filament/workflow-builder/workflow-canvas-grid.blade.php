<svg class="workflow-canvas-grid" aria-hidden="true" focusable="false" x-id="['workflow-grid']" wire:ignore>
    <defs>
        <pattern x-bind:id="$id('workflow-grid')" patternUnits="userSpaceOnUse"
            x-bind:width="gridSpacing" x-bind:height="gridSpacing"
            x-bind:pattern-transform.camel="gridTransform()">
            @if($gridCrosses ?? false)
                <path data-workflow-grid-mark="cross" d="M-.5 -2.5h1v2h2v1h-2v2h-1v-2h-2v-1h2z"
                    x-bind:transform="`translate(${gridSpacing / 2} ${gridSpacing / 2})`" fill-opacity="0.68"/>
            @else
                <rect x-bind:x="gridSpacing / 2 - 1" x-bind:y="gridSpacing / 2 - 1" width="2" height="2" fill-opacity="0.8"/>
            @endif
        </pattern>
    </defs>
    <rect width="100%" height="100%" x-bind:fill="`url(#${$id('workflow-grid')})`" x-bind:opacity="gridOpacity()"/>
</svg>
