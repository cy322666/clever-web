@php
    $path = $getStatePath();
    $staffPath = $field->getContainer()->getStatePath() . '.staffs';
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        style="display: grid; gap: .625rem"
        x-data="{
            get values() {
                const shares = this.$wire.$get(@js($path)) ?? {}
                const ids = this.$wire.$get(@js($staffPath)) ?? []
                return ids.map(id => String(shares[id] ?? '').replace(',', '.'))
            },
            get total() {
                return this.values.reduce((sum, v) => sum + (this.valid(v) ? Math.round(Number(v) * 100) : 0), 0)
            },
            valid(v) { return /^\d{1,3}(\.\d{1,2})?$/.test(v) && Number(v) <= 100 },
            format(n) { return (n / 100).toLocaleString('ru-RU') + '%' },
            get hint() {
                if (this.values.some(v => v && !this.valid(v))) return 'Укажите от 0 до 100%, до двух знаков после запятой'
                if (this.total > 10000) return 'Уберите ' + this.format(this.total - 10000)
                if (this.total < 10000) return 'Осталось ' + this.format(10000 - this.total)
                return this.values.includes('') ? 'Заполните все доли' : ''
            }
        }"
    >
        @foreach ($ids as $id)
            <div wire:key="{{ $path }}-{{ $id }}" style="display: grid; grid-template-columns: minmax(0, 1fr) 7rem; align-items: center; gap: 1rem">
                <label for="{{ $path }}.{{ $id }}" style="overflow-wrap: anywhere">{{ $names[$id] ?? 'Сотрудник' }}</label>
                <x-filament::input.wrapper suffix="%">
                    <x-filament::input id="{{ $path }}.{{ $id }}" wire:model="{{ $path }}.{{ $id }}"
                        type="text" inputmode="decimal" autocomplete="off" required style="text-align: right" />
                </x-filament::input.wrapper>
            </div>
        @endforeach
        <div role="status" style="display: flex; justify-content: space-between; flex-wrap: wrap; gap: .5rem; border-top: 1px solid #8884; padding-top: .625rem">
            <strong x-text="'Итого: ' + format(total)"></strong>
            <span x-text="hint" :style="total > 10000 ? 'color: var(--danger-500)' : ''"></span>
        </div>
    </div>
</x-dynamic-component>
