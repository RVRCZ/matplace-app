{{--
    The fixed prices by size inside an article ([prices: statue] / [prices: trophy], App\Support\BlogEmbeds → App\Support\SiteNumbers::rows):
    the settings statue_prices / trophy_series_prices as the order charges them, in the reader's currency, read when the page is shown.
    $rows: [[size words, price], …]; $which: statue | trophy.
--}}
<table data-blog-prices="{{ $which }}">
    <thead><tr><th>{{ __('blog.prices.size.'.$which) }}</th><th>{{ __('blog.prices.price') }}</th></tr></thead>
    <tbody>
        @foreach($rows as [$size, $price])
            <tr><td>{{ $size }}</td><td class="num">{{ $price }}</td></tr>
        @endforeach
    </tbody>
</table>
<p class="text-sm text-muted">{{ __('blog.prices.note.'.$which) }}</p>
