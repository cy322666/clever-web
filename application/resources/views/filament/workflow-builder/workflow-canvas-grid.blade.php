<svg class="workflow-canvas-grid" aria-hidden="true" focusable="false" x-id="['workflow-grid']" wire:ignore>
    <defs>
        <pattern x-bind:id="$id('workflow-grid')" patternUnits="userSpaceOnUse"
            x-bind:width="gridSpacing" x-bind:height="gridSpacing"
            x-bind:pattern-transform.camel="gridTransform()">
            <rect x-bind:x="gridSpacing / 2 - 1" x-bind:y="gridSpacing / 2 - 1" width="2" height="2" fill-opacity="0.8"/>
        </pattern>
    </defs>
    <rect width="100%" height="100%" x-bind:fill="`url(#${$id('workflow-grid')})`" x-bind:opacity="gridOpacity()"/>
</svg>
