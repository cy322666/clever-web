@include('filament.integrations.pricing-cards', [
    'plans' => collect($periods)->map(fn (string $label, int $months) => [
        'term' => $label,
        'price' => $prices[$months.'_month'],
    ]),
])
