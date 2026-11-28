<x-filament-panels::page>
    @include('filament.workflow-builder.workflow-admin-context')

    <p class="workflow-execution-note">
        Только просмотр.
        @if($this->replayRecordedOnly)
            Исходная схема запуска не сохранена. Показаны записанные шаги.
        @endif
    </p>

    <div class="workflow-editor-page">
        <x-filament-workflows::workflow-builder page-mode />
    </div>
</x-filament-panels::page>
