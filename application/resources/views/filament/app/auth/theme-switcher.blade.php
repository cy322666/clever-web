@if (filament()->hasDarkMode() && ! filament()->isDarkModeForced() && filament()->hasThemeSwitcher())
    {{-- The standalone switcher replaces the dropdown's close() and keyboard handling. --}}
    <div
        class="fi-simple-layout-header"
        role="menubar"
        aria-label="{{ __('filament-panels::layout.actions.theme_switcher.label') }}"
        x-data="{ close() {} }"
        x-init="$nextTick(() => ($el.querySelector('[aria-checked=true]') ?? $focus.getFirst()).tabIndex = 0)"
        x-on:focusin="$focus.all().forEach(button => button.tabIndex = button === $event.target ? 0 : -1)"
        x-on:keydown.left.prevent="$focus.wrap().previous()"
        x-on:keydown.right.prevent="$focus.wrap().next()"
        x-on:keydown.home.prevent="$focus.first()"
        x-on:keydown.end.prevent="$focus.last()"
    >
        <x-filament-panels::theme-switcher />
    </div>
@endif
