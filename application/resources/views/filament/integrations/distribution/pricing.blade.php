<style>
    .fi-modal-window.distribution-pricing-modal {
        background-color: var(--clever-surface) !important;
    }
    .distribution-pricing-modal .sqns-pricing {
        display: grid;
        gap: .75rem;
        grid-template-columns: 1fr;
    }
    .distribution-pricing-modal .sqns-pricing__plan {
        min-width: 0;
        padding: .875rem 1rem;
        border: 1px solid var(--clever-border);
        border-radius: .625rem;
        background: var(--clever-surface-muted);
    }
    .distribution-pricing-modal .sqns-pricing__term {
        font-size: .8125rem;
        line-height: 1.25rem;
        color: var(--clever-muted);
    }
    .distribution-pricing-modal .sqns-pricing__price {
        margin-top: .25rem;
        font-size: 1.375rem;
        line-height: 1.75rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: var(--clever-text);
    }
    @media (min-width: 40rem) {
        .distribution-pricing-modal .sqns-pricing {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
    }
</style>

@include('filament.integrations.pricing-cards', [
    'plans' => collect([1 => '1 месяц', 6 => '6 месяцев', 12 => '12 месяцев'])->map(fn (string $term, int $months) => [
        'term' => $term,
        'price' => str_replace("\u{20BD}", 'руб.', $prices[$months.'_month']),
    ]),
])
