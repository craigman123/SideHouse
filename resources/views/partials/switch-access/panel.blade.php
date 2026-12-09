@if ($switchAccessState['can_switch'] ?? false)
    <details class="switch-access-panel" data-switch-access>
        <summary class="switch-access-trigger" aria-label="Switch access view" title="Switch access">
            <svg class="switch-access-icon" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="m18.77 16.27 1.69 1.07A9.97 9.97 0 0 0 22 12h-2c0 1.52-.43 2.99-1.23 4.27"></path><path d="M14.2 21.76c1.85-.42 3.53-1.35 4.87-2.69l-1.41-1.41a8.1 8.1 0 0 1-3.9 2.15z"></path><path d="M6.66 20.46A9.97 9.97 0 0 0 12 22v-2c-1.52 0-2.99-.43-4.27-1.23z"></path><path d="m4.19 13.76-1.95.44c.42 1.85 1.35 3.53 2.69 4.87l1.41-1.41a8.1 8.1 0 0 1-2.15-3.9"></path><path d="M5.23 7.73 3.54 6.66A9.97 9.97 0 0 0 2 12h2c0-1.52.43-2.99 1.23-4.27"></path><path d="M10.24 4.19 9.8 2.24c-1.85.42-3.53 1.35-4.87 2.69l1.41 1.41a8.1 8.1 0 0 1 3.9-2.15"></path><path d="M17.34 3.54A9.97 9.97 0 0 0 12 2v2c1.52 0 2.99.43 4.27 1.23z"></path><path d="M21.76 9.8c-.42-1.85-1.35-3.53-2.69-4.87l-1.41 1.41a8.1 8.1 0 0 1 2.15 3.9z"></path></svg>
            <span class="switch-access-trigger-copy"><strong>Switch access</strong><small>Viewing as {{ $switchAccessState['label'] }}</small></span>
            <span class="switch-access-chevron" aria-hidden="true">⌄</span>
        </summary>
        <div class="switch-access-options" role="group" aria-label="Choose an access view">
            @foreach (['admin' => 'Admin', 'owner' => 'Owner', 'staff' => 'Staff', 'customer' => 'Customer'] as $role => $label)
                <form method="POST" action="{{ route('view-as.switch') }}">
                    @csrf
                    <button type="submit" name="role" value="{{ $role }}" @if ($switchAccessState['selected_role'] === $role) aria-current="true" @endif>
                        <span>{{ $label }}</span>
                        @if ($switchAccessState['selected_role'] === $role)
                            <svg class="switch-access-check" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-label="Current view"><path d="m4 10 4 4 8-8"/></svg>
                        @endif
                    </button>
                </form>
            @endforeach
        </div>
    </details>
@endif
