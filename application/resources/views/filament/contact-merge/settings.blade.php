@php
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
                <p wire:ignore role="status" class="cm-message cm-help" data-cm-hook-notice></p>
                <form wire:submit="saveRules" class="cm-native-form" data-cm-rules>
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
            <aside class="cm-sidebar">
                <x-filament::section compact>
                    <div class="cm-sidebar-actions">
                        <x-filament::button color="gray" icon="heroicon-o-book-open"
                            x-on:click="$dispatch('open-modal', {id: 'contact-merge-guide'})">
                            Инструкция
                        </x-filament::button>
                        <x-filament::button tag="a" href="#contact-merge-scan" :spa-mode="false" icon="heroicon-o-arrow-path">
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

                <x-filament::section compact id="contact-merge-scan" heading="Обработка базы" wire:ignore>
                    <x-slot name="afterHeader">
                        <x-filament::icon-button color="gray" icon="heroicon-o-arrow-path" data-cm-refresh
                            label="Обновить статус" tooltip="Обновить статус" />
                    </x-slot>
                    <div class="cm-scan-body">
                        <dl class="cm-access">
                            <div hidden data-cm-allowance>
                                <dt>Лимит склеек</dt>
                                <dd data-cm-quota aria-live="polite"></dd>
                            </div>
                            <div>
                                <dt>Последний запуск</dt>
                                <dd data-cm-scan-date></dd>
                                <dd data-cm-scan-status aria-live="polite">Загрузка…</dd>
                            </div>
                        </dl>
                        <p class="cm-help">Анализ покажет дубли в истории.</p>
                        <fieldset class="cm-scan-actions" data-cm-scan-actions disabled>
                            <x-filament::button size="sm" data-cm-start="analyze">Запустить анализ</x-filament::button>
                            <x-filament::button size="sm" color="gray" data-cm-merge disabled x-on:click="$dispatch('open-modal', {id: 'contact-merge-confirm'})">
                                Объединить дубли в базе
                            </x-filament::button>
                        </fieldset>
                        <p class="cm-message" role="status" data-cm-scan-message></p>
                    </div>
                    <x-filament::modal id="contact-merge-confirm" heading="Объединить дубли в базе?" width="md"
                        description="Виджет объединит контакты в amoCRM по сохранённым правилам в пределах доступного лимита.">
                        <x-slot name="footerActions">
                            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', {id: 'contact-merge-confirm'})">
                                Отмена
                            </x-filament::button>
                            <x-filament::button data-cm-start="merge" data-cm-merge disabled x-on:click="$dispatch('close-modal', {id: 'contact-merge-confirm'})">
                                Подтвердить
                            </x-filament::button>
                        </x-slot>
                    </x-filament::modal>
                </x-filament::section>
            </aside>
        </div>

        <x-filament::modal id="contact-merge-account" heading="Подключение amoCRM" width="md">
            <dl class="cm-access">
                <div><dt>Аккаунт</dt><dd wire:ignore data-cm-account>{{ $account?->subdomain ?: 'Не подключён' }}</dd></div>
                <div><dt>Обработка контактов</dt><dd wire:ignore data-cm-status>Загрузка…</dd></div>
                <div><dt>Автосклейка</dt><dd wire:ignore data-cm-hook-status>Загрузка…</dd></div>
            </dl>
        </x-filament::modal>

        <x-filament::modal id="contact-merge-guide" heading="Как настроить автосклейку" width="lg">
            <ol class="cm-instructions">
                <li>Подключите аккаунт кнопкой «Подключить amoCRM» в шапке страницы.</li>
                <li>Выберите поля поиска, задайте исключения и укажите, какая карточка будет основной. Сохраните правила.</li>
                <li>В блоке «Обработка базы» запустите анализ. Проверьте найденные пары по кнопке «История» в шапке, затем запустите объединение.</li>
                <li>Включите автосклейку в правилах. При создании и изменении контакта виджет проверит его дубли. При изменении сделки он проверит все привязанные контакты. Отмена доступна в истории, если её поддерживает amoCRM.</li>
            </ol>
        </x-filament::modal>

        <x-filament::modal id="contact-merge-pricing" heading="Тарифы автосклейки" width="lg">
            <p class="cm-help">За тестовый период доступно {{ \App\Services\ContactMerge\TrialLimit::LIMIT }} склеек суммарно для обработки базы и автосклейки. На платном тарифе количество склеек не ограничено. Анализ не расходует лимит.</p>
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

    </clever-contact-merge-panel>
</x-filament-panels::page>
