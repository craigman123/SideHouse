@extends('owner.layouts.app')

@section('title', 'Overview | Owner | Side House')
@section('page-title', 'Overview')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/owner/owner-overview.css') . '?v=' . filemtime(public_path('css/owner/owner-overview.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/shared/overview-border.css') . '?v=' . filemtime(public_path('css/shared/overview-border.css')) }}">
@endpush

@section('content')
    @include('partials.management.overview')
    @include('partials.overview-metrics', [
        'overviewMetricsUrl' => route('owner.overview.data'),
        'overviewMetricsBookingsRoute' => 'owner.bookings',
        'overviewMetricsActivityUrl' => route('owner.activity-logs'),
        'showOpenPlaySessions' => true,
    ])
@endsection
