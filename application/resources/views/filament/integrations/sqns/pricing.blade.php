<dl class="sqns-pricing">
    @foreach ($periods as $months => $label)
        <div class="sqns-pricing__plan">
            <dt class="sqns-pricing__term">{{ $label }}</dt>
            <dd class="sqns-pricing__price">{{ $prices[$months.'_month'] }}</dd>
        </div>
    @endforeach
</dl>
