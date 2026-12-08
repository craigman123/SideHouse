@if ($switchAccessState['show_banner'] ?? false)
    <aside class="view-as-banner" role="status" aria-label="Current access view">
        <div class="view-as-banner-copy">
            <strong>Viewing as {{ $switchAccessState['label'] }}</strong>
            @if ($switchAccessState['effective_role'] === 'user')
                <span>This is your own admin account. Bookings, payments and profile changes apply to you.</span>
            @else
                <span>Your current pages and actions follow the {{ strtolower($switchAccessState['label']) }} role.</span>
            @endif
        </div>
        <form method="POST" action="{{ route('view-as.reset') }}">
            @csrf
            <button type="submit">Return to Admin</button>
        </form>
    </aside>
@endif
