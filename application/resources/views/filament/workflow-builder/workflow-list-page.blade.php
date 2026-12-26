<x-filament-panels::page class="workflow-list-page">
    @include('filament.workflow-builder.workflow-overview-nav', ['active' => 'workflows', 'folder' => $this->workflowGroupFilter, 'launch' => $this->workflowLaunchFilter])
    @php($assetsUrl = $this->workflowAssetsUrl)
    @if ($assetsUrl)
        @foreach (['select', 'code-editor'] as $widget)
            <link rel="modulepreload" fetchpriority="low" href="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc($widget, 'filament/forms') }}" />
        @endforeach
    @endif
    <div class="workflow-overview" wire:poll.5s="{{ $assetsUrl ? 'refreshWorkflowList' : '$refresh' }}"
        @if ($assetsUrl)
            wire:navigate:scroll
            data-workflow-assets="{{ $assetsUrl }}"
            data-workflow-list="{{ \App\Filament\WorkflowBuilder\Resources\WorkflowResource::getUrl('index') }}"
            x-init="preloadWorkflowEditor($el.dataset.workflowAssets, $el, $wire)"
            x-on:click="visitWorkflowEditor($event, $el.dataset.workflowList)"
        @endif
    >
        <section class="workflow-overview__content">
            @if($this->workflowGroupFilter !== null || $this->workflowLaunchFilter !== null)
            <header class="workflow-overview__heading">
                <h2>{{ $this->workflowLaunchFilter !== null ? $this->selectedLaunchTypeLabel() : ($this->workflowGroupFilter === '__without_group__' ? 'Без папки' : $this->workflowGroupFilter) }}</h2>
                @if(filled($this->workflowGroupFilter) && $this->workflowGroupFilter !== '__without_group__')
                    <div>{{ $this->renameFolderAction }} {{ $this->deleteFolderAction }}</div>
                @endif
            </header>
            @endif
            {{ $this->table }}
        </section>
    </div>
</x-filament-panels::page>
