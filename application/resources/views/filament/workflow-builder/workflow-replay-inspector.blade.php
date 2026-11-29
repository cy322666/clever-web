<aside class="workflow-inspector workflow-node-settings workflow-replay-inspector" x-ref="replayInspector" wire:ignore
    aria-label="Сохранённые настройки ноды" x-bind:aria-label="'Настройки: ' + debugNodeName(selectedDebugId)"
    x-bind:hidden="!replaySettingsOpen" x-bind:style="replaySettingsPosition" x-bind:data-placement="replaySettingsPlacement"
    x-on:resize.window="queueReplaySettingsPosition()" x-on:scroll.window.capture="queueReplaySettingsPosition()"
    x-on:pointerdown.window.capture="dismissReplaySettings($event)" x-on:keydown.escape.window="closeReplaySettings()" hidden>
    <div class="workflow-inspector__fields workflow-inspector__pane workflow-node-settings__parameters">
        @if($this->replayRecordedOnly)
            <p class="workflow-replay-inspector__empty">Исходные настройки ноды не сохранены.</p>
        @else
            <script type="application/json" data-workflow-replay-schemas>{!! json_encode($this->getReplayInspectorSchemas(), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) !!}</script>
            <fieldset disabled aria-label="Сохранённые настройки ноды" data-local-inspector-fields></fieldset>
        @endif
    </div>
</aside>
