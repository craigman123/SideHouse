@extends('layouts.app')

@section('title', 'Configuration | Side House')
@section('page-title', 'Configuration')
    
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/shared/dashboard-base.css') . '?v=' . filemtime(public_path('css/shared/dashboard-base.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/admin/admin-schedule.css') }}">
    <link rel="stylesheet" href="{{ asset('css/admin/admin-configuration.css') }}">
    <link rel="stylesheet" href="{{ asset('css/shared/christmas-config.css') . '?v=' . filemtime(public_path('css/shared/christmas-config.css')) }}">
@endpush

@section('content')
    @include('partials.management.configuration')
@endsection

@push('scripts')
    <script src="{{ asset('js/shared/schedule.js') . '?v=' . filemtime(public_path('js/shared/schedule.js')) }}" defer></script>
@endpush
