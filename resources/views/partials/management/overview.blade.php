    <section class="admin-overview-page" aria-label="{{ ($ownerView ?? false) ? 'Owner overview' : 'Admin overview' }}">
    <p class="overview-intro">A quick look at bookings and earnings at <strong>Side House</strong>.</p>

    <div class="card-grid">
        <div class="card has-card-icon overview-gradient-border">
            <p class="label card-icon-label">Total Income<x-card-icon name="trending-up" /></p>
            <p class="value income" data-count-up>₱{{ number_format($totalIncome, 2) }}</p>
        </div>

        <div class="card has-card-icon overview-gradient-border">
            <p class="label card-icon-label">Today's Income<x-card-icon name="peso-coin" /></p>
            <p class="value income" data-count-up>₱{{ number_format($todayIncome, 2) }}</p>
        </div>

        <div class="card has-card-icon overview-gradient-border">
            <p class="label card-icon-label">Total Bookings<x-card-icon name="calendar" /></p>
            <p class="value bookings" data-count-up>{{ $totalBookings }}</p>
        </div>

        <div class="card has-card-icon overview-gradient-border">
            <p class="label card-icon-label">Today's Bookings<x-card-icon name="calendar" /></p>
            <p class="value bookings" data-count-up>{{ $todayBookings }}</p>
        </div>
    </div>

    <div class="panel overview-gradient-border">
    <h2>Upcoming Bookings</h2>

    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Customer</th>
                    <th>Date</th>
                    <th>Time</th>
                    <th class="col-num">Amount</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($upcomingBookings as $booking)
                    <tr>
                        <td data-label="Customer">{{ $booking->customer_name }}</td>
                        <td data-label="Date">{{ \Illuminate\Support\Carbon::parse($booking->date)->format('M j, Y') }}</td>
                        <td data-label="Time">{{ \Illuminate\Support\Carbon::parse($booking->start_time)->format('g:i A') }} - {{ \Illuminate\Support\Carbon::parse($booking->end_time)->format('g:i A') }}</td>
                        <td class="col-num" data-label="Amount">₱{{ number_format($booking->amount, 2) }}</td>
                        <td data-label="Status">
                            <span class="status {{ $booking->status === 'paid' ? 'status-paid' : 'status-pending' }} {{ $booking->status === 'confirmed' ? 'status-confirmed' : '' }} {{ $booking->status === 'cancelled' ? 'status-cancelled' : '' }} {{ $booking->status === 'expired' ? 'status-expired' : '' }}">
                                {{ ucfirst($booking->status) }}
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="empty-row">No upcoming bookings yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
</section>
