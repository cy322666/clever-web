@php
    $tabs = [
        'rules' => ['Правила', 'heroicon-o-adjustments-horizontal'],
        'scan' => ['Обработка базы', 'heroicon-o-circle-stack'],
    ];
    $versionedAsset = static fn (string $path): string => asset($path).'?v='.substr(hash_file('sha256', public_path($path)), 0, 12);
    $endDate = $subscription['ends_at'] ?? null;
@endphp

@push('styles')
    <link rel="stylesheet" data-navigate-track href="{{ $versionedAsset('css/app/contact-merge.css') }}">
    <script type="module" data-navigate-track src="{{ $versionedAsset('js/app/contact-merge.js') }}"></script>
@endpush

<x-filament-panels::page>
    <clever-contact-merge-panel
        wire:key="contact-merge-panel-{{ $this->getRecord()->getKey() }}"
        class="clever-contact-merge"
        @if ($canConnectShared) data-connect-shared @endif
        data-can-configure="{{ (int) $canConfigure }}"
        data-csrf="{{ csrf_token() }}"
        data-api="{{ url('/contact-merge/panel-api') }}"
    >
        <p wire:ignore role="status" aria-live="polite" data-cm-auth-feedback></p>
        <p wire:ignore role="status" aria-live="polite" class="cm-message" data-cm-message></p>

        <div class="cm-layout">
            <div class="cm-main">
                <x-filament::tabs label="Разделы автосклейки" data-cm-tabs wire:ignore>
                    @foreach ($tabs as $key => [$label, $icon])
                        <x-filament::tabs.item :active="$loop->first" :icon="$icon" :data-tab="$key">
                            {{ $label }}
                        </x-filament::tabs.item>
                    @endforeach
                </x-filament::tabs>
                <div data-cm-rules wire:ignore.self>
                    <form wire:submit="saveRules" class="cm-native-form">
                        {{ $this->form }}

                        @if ($canEditRules)
                            <div>
                                <x-filament::button type="submit" wire:target="saveRules" wire:loading.attr="disabled">
                                    Сохранить правила
                                </x-filament::button>
                            </div>
                        @endif
                    </form>
                </div>
                <div data-cm-content wire:ignore hidden></div>
            </div>
            <aside>
                <x-filament::section compact>
                    <div class="cm-sidebar-actions">
                        <x-filament::button color="gray" icon="heroicon-o-book-open"
                            x-on:click="$dispatch('open-modal', {id: 'contact-merge-guide'})">
                            Инструкция
                        </x-filament::button>
                        <x-filament::button icon="heroicon-o-arrow-path"
                            x-on:click="$el.closest('clever-contact-merge-panel').querySelector('[data-tab=scan]').click()">
                            Обработать базу
                        </x-filament::button>
                        <x-filament::button color="gray" icon="heroicon-o-tag"
                            x-on:click="$dispatch('open-modal', {id: 'contact-merge-pricing'})">
                            Тарифы
                        </x-filament::button>
                        <x-filament::button tag="a" color="gray" icon="heroicon-o-chat-bubble-left-right"
                            href="https://t.me/cleverplatform_support_bot" target="_blank" rel="noopener noreferrer">
                            Оплатить виджет
                        </x-filament::button>
                    </div>
                </x-filament::section>
            </aside>
        </div>

        <x-filament::modal id="contact-merge-account" heading="Подключение amoCRM" width="md">
            <dl class="cm-access">
                <div><dt>Аккаунт</dt><dd wire:ignore data-cm-account>{{ $account?->subdomain ?: 'Не подключён' }}</dd></div>
                <div><dt>Обработка контактов</dt><dd wire:ignore data-cm-status>Загрузка…</dd></div>
                <div><dt>Автосклейка по вебхукам</dt><dd wire:ignore data-cm-hook-status>Загрузка…</dd></div>
            </dl>
        </x-filament::modal>

        <x-filament::modal id="contact-merge-guide" heading="Как настроить автосклейку" width="lg">
            <ol class="cm-instructions">
                <li>Подключите аккаунт кнопкой «Подключить amoCRM» в шапке страницы.</li>
                <li>В разделе «Правила» выберите поля поиска, задайте исключения и укажите, какая карточка будет основной. Сохраните правила.</li>
                <li>Откройте «Обработка базы» и запустите анализ. Найденные пары появятся в истории. После проверки можно запустить объединение.</li>
                <li>Для новых и изменённых контактов включите автоматическую обработку в правилах. В истории можно отменить склейки, для которых доступен откат amoCRM.</li>
            </ol>
        </x-filament::modal>

        <x-filament::modal id="contact-merge-pricing" heading="Тарифы автосклейки" width="lg">
            <dl class="cm-access">
                <div>
                    <dt>Подписка</dt>
                    <dd>
                        <x-filament::badge :color="$subscription['active'] ? 'success' : 'gray'">
                            {{ ($subscription['label'] ?? '') ?: 'Не активирована' }}
                        </x-filament::badge>
                    </dd>
                </div>
                @if ($endDate)
                    <div>
                        <dt>Действует до</dt>
                        <dd>{{ rescue(fn () => \Illuminate\Support\Carbon::parse($endDate)->format('d.m.Y'), (string) $endDate, false) }}</dd>
                    </div>
                @endif
                @foreach ($plans as $plan)
                    <div>
                        <dt>{{ $plan->name }}</dt>
                        <dd>{{ $plan->price_label ?: (isset($plan->price_rub) ? number_format($plan->price_rub, 0, ',', ' ').' руб.' : 'По запросу') }}</dd>
                    </div>
                @endforeach
            </dl>
            @if ($plans->isEmpty())
                <p class="cm-help">Стоимость и условия продления можно уточнить через кнопку «Оплатить виджет».</p>
            @endif
        </x-filament::modal>

        <template data-cm-template="section">
            <x-filament::section>
                <x-slot name="heading"><span data-cm-title></span></x-slot>
                <div class="cm-fields" data-cm-body></div>
            </x-filament::section>
        </template>
        <template data-cm-template="field-wrapper">
            <x-filament::input.wrapper>
                <span data-cm-control></span>
            </x-filament::input.wrapper>
        </template>
        @foreach (['gray', 'primary'] as $color)
            <template data-cm-template="button-{{ $color }}">
                <x-filament::button :color="$color"><span data-cm-label></span></x-filament::button>
            </template>
        @endforeach
    </clever-contact-merge-panel>
</x-filament-panels::page>
