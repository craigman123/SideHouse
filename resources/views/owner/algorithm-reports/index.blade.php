@extends('owner.layouts.app')

@section('title', 'Algorithm Reports | Owner | Side House')
@section('page-title', 'Algorithm Reports')

@section('content')
    <section id="algorithmReportsPage" data-algorithm-reports-url="{{ $dataUrl }}">
        <h2>Algorithm Reports</h2>
        <p>Paid bookings are counted by booking date. Booked hours, peak hours, and occupancy use active booking slots and each slot's own date and time, including overnight slots.</p>
        <p>Report data is read-only and uses explainable booking statistics.</p>
    </section>
@endsection
