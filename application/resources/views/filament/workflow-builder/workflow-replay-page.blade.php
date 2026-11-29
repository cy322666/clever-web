<x-filament-panels::page>
    @include('filament.workflow-builder.workflow-admin-context')

    @if($this->replayRecordedOnly)
        <p class="workflow-execution-note">
            Исходная схема запуска не сохранена. Показаны записанные шаги.
        </p>
    @endif

    <div class="workflow-editor-page">
        <x-filament-workflows::workflow-builder page-mode />
    </div>
</x-filament-panels::page>
