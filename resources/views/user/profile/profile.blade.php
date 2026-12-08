@extends($profileLayout)

@section('title', $profileTitle ?? 'Profile | Side House')
@section('page-title', 'My Profile')
@section('page-class', 'user-profile-page')

@push('styles')
    @foreach ($profileStylesheets as $stylesheet)
        <link rel="stylesheet" href="{{ asset($stylesheet) }}?v={{ filemtime(public_path($stylesheet)) }}">
    @endforeach
@endpush

@section('content')
        @include('partials.profile.shared-content')
@endsection

@push('scripts')
    <script src="{{ asset('js/user/profile.js') }}?v={{ filemtime(public_path('js/user/profile.js')) }}" defer></script>
    @if ($profileSecurityView === 'partials.profile.security.customer')
        <script src="{{ asset('js/auth/vendor/simplewebauthn-browser-14.0.0.min.js') }}?v=14.0.0" defer></script>
        <script src="{{ asset('js/auth/passkeys.js') }}?v={{ filemtime(public_path('js/auth/passkeys.js')) }}" defer></script>
    @endif
    @foreach ($profileScripts as $script)
        <script src="{{ asset($script) }}?v={{ filemtime(public_path($script)) }}" defer></script>
    @endforeach
@endpush
