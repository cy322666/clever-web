<dl class="sqns-pricing">
    @foreach ($plans as $plan)
        <div class="sqns-pricing__plan">
            <dt class="sqns-pricing__term">{{ $plan['term'] }}</dt>
            <dd class="sqns-pricing__price">{{ $plan['price'] }}</dd>
        </div>
    @endforeach
</dl>
