@if (! empty($card['url']))
    <a
        class="overview-metric-card overview-metric-card--link has-card-icon"
        data-accent="{{ $card['accent'] }}"
        data-metric-link="{{ $card['key'] }}"
        href="{{ $card['url'] }}"
        aria-label="{{ $card['aria_label'] }}"
    >
@else
    <article
        class="overview-metric-card"
        data-accent="{{ $card['accent'] }}"
        data-metric-link="{{ $card['key'] }}"
    >
@endif
    <div class="overview-metric-card-header">
        <h3>{{ $card['title'] }}</h3>
        <x-card-icon :name="$card['icon']" />
    </div>
    <p data-metric-value="{{ $card['key'] }}">{{ $card['value'] }}</p>
    <span data-metric-detail="{{ $card['key'] }}">{{ $card['detail'] ?? '' }}</span>
@if (! empty($card['url']))
    </a>
@else
    </article>
@endif
