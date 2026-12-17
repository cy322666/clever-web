<x-filament-panels::page>
    @php
        $setting = $this->getRecord();
        $account = $setting->account;
        $reconnectShared = $account && (int) $account->user_id === (int) $setting->user_id
            && in_array($account->widget, [null, \App\Models\Core\Account::DEFAULT_WIDGET], true)
            && (!$account->active || !$account->amo_account_id || blank($account->refresh_token));
    @endphp
    <link rel="stylesheet" href="{{ asset('css/app/contact-merge.css') }}">
    <clever-contact-merge-panel wire:ignore
        @if (!$setting->account_id || $reconnectShared) data-connect-shared @endif
        data-csrf="{{ csrf_token() }}" data-api="{{ url('/contact-merge/panel-api') }}"></clever-contact-merge-panel>
    <script type="module" src="{{ asset('js/app/contact-merge.js') }}"></script>
</x-filament-panels::page>
