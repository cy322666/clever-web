<dl class="sqns-pricing">
    @foreach (['3_month' => '3 месяца', '6_month' => '6 месяцев', '12_month' => '12 месяцев', '24_month' => '24 месяца'] as $term => $label)
        <div class="sqns-pricing__plan">
            <dt class="sqns-pricing__term">{{ $label }}</dt>
            <dd class="sqns-pricing__price">{{ $prices[$term] }}</dd>
        </div>
    @endforeach
</dl>
