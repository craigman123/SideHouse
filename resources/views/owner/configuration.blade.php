@extends('owner.layouts.app')
@section('title', 'Configuration | Owner | Side House')
@section('page-title', 'Configuration')
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/owner/owner-base.css') . '?v=' . filemtime(public_path('css/owner/owner-base.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/owner/owner-schedule.css') . '?v=' . filemtime(public_path('css/owner/owner-schedule.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/owner/owner-configuration.css') . '?v=' . filemtime(public_path('css/owner/owner-configuration.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/shared/christmas-config.css') . '?v=' . filemtime(public_path('css/shared/christmas-config.css')) }}">
@endpush
@section('content')
    @include('partials.management.configuration')
@endsection
@push('scripts')
    <script src="{{ asset('js/shared/schedule.js') . '?v=' . filemtime(public_path('js/shared/schedule.js')) }}" defer></script>
@endpush
