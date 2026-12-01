@extends($membershipLayout)

@section('title', 'Memberships | Side House')
@section('page-title', 'Memberships')

@push('styles')
    <link rel="stylesheet" href="{{ asset($membershipModalStylesheet) }}?v={{ filemtime(public_path($membershipModalStylesheet)) }}">
    <link rel="stylesheet" href="{{ asset('css/admin/memberships.css') }}?v={{ filemtime(public_path('css/admin/memberships.css')) }}">
@endpush

@php
    $membershipModalHasErrors = $errors->hasAny([
        'type',
        'title',
        'description',
        'price',
        'discount_type',
        'discount_value',
        'players',
        'expiry_date',
        'status',
    ]);
    $editingPlanId = old('editing_plan_id', $editingPlan?->id);
    $formType = old('type', $editingPlan?->type ?? '');
@endphp

@section('content')
    <section class="memberships-page" aria-label="Memberships">
        <div id="flash-data" data-success="{{ session('success') }}"></div>

        <header class="memberships-header">
            <p class="memberships-header-description">Create Coupon and Card plans. Each QR contains plan information only; it is not a redemption code.</p>
            <button type="button" class="memberships-button memberships-button-primary" id="openMembershipModal" aria-haspopup="dialog" aria-controls="membershipModal">
                Add membership
            </button>
        </header>

        @if ($membershipPlans->isEmpty())
            <p class="memberships-empty">No memberships have been created yet.</p>
        @else
            <div class="memberships-grid">
                @foreach ($membershipPlans as $membershipPlan)
                    @php
                        $currentMembersCount = (int) $membershipPlan->current_members_count;
                        $planData = [
                            'id' => $membershipPlan->id,
                            'type' => $membershipPlan->type,
                            'title' => $membershipPlan->name,
                            'description' => $membershipPlan->description ?? '',
                            'price' => $membershipPlan->price,
                            'discountType' => $membershipPlan->discount_type,
                            'discountValue' => $membershipPlan->discount_value,
                            'players' => $membershipPlan->players,
                            'expiryDate' => $membershipPlan->expiry_date?->toDateString() ?? '',
                            'status' => $membershipPlan->status,
                            'hasMembers' => (int) $membershipPlan->memberships_count > 0,
                        ];
                    @endphp
                    <article @class([
                        'membership-card',
                        'membership-card--coupon' => $membershipPlan->type === 'coupon',
                        'membership-card--card' => $membershipPlan->type === 'card',
                        'membership-card--unset' => $membershipPlan->type === null,
                        'membership-card--expiring-soon' => $membershipPlan->expiry_status === 'expiring-soon',
                    ])>
                        <div class="membership-card-visual">
                            @if ($membershipPlan->type === 'coupon')
                                <span class="membership-type-icon-box" aria-label="Coupon plan icon">
                                    <svg class="membership-type-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M4 5h16v4a3 3 0 0 0 0 6v4H4v-4a3 3 0 0 0 0-6V5Z"></path>
                                        <path d="M13 8v1m0 3v1m0 3v1"></path>
                                    </svg>
                                </span>
                            @elseif ($membershipPlan->type === 'card')
                                <span class="membership-type-icon-box membership-type-icon-box--card" aria-label="Card plan icon">
                                    <svg class="membership-type-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <rect x="3" y="5" width="18" height="14" rx="2"></rect>
                                        <path d="M3 10h18M7 15h3"></path>
                                    </svg>
                                </span>
                            @endif
                            <div class="membership-card-qr">
                                <img
                                    src="data:image/svg+xml;base64,{{ base64_encode($membershipPlan->qr_svg) }}"
                                    alt="QR code with plan information for {{ $membershipPlan->name }}"
                                    width="256"
                                    height="256"
                                >
                            </div>
                        </div>

                        <div class="membership-card-content">
                            <div class="membership-card-heading">
                                <div class="membership-card-title-row">
                                    <h2 class="membership-card-title">{{ $membershipPlan->name }}</h2>
                                    <span class="membership-type-badge membership-type-badge--{{ $membershipPlan->type ?? 'unset' }}">
                                        {{ $membershipPlan->type ? ucfirst($membershipPlan->type) : 'Set type' }}
                                    </span>
                                </div>
                                <span class="membership-status-badge membership-status-badge--{{ $membershipPlan->status_badge_class }}">
                                    {{ $membershipPlan->status_badge_label }}
                                </span>
                                @if ($membershipPlan->description)
                                    <p class="membership-card-description">{{ $membershipPlan->description }}</p>
                                @endif
                            </div>

                            <dl class="membership-card-details">
                                <div>
                                    <dt>Discount</dt>
                                    <dd>
                                        @if ($membershipPlan->discount_type === 'percentage')
                                            {{ number_format((float) $membershipPlan->discount_value, 0) }}% off
                                        @else
                                            ₱{{ number_format((float) $membershipPlan->discount_value, 2) }} off
                                        @endif
                                    </dd>
                                </div>
                                <div>
                                    <dt>Price</dt>
                                    <dd>{{ (float) $membershipPlan->price === 0.0 ? 'Free' : '₱'.number_format((float) $membershipPlan->price, 2) }}</dd>
                                </div>
                                @if ($membershipPlan->type === 'card')
                                    <div>
                                        <dt>Member limit</dt>
                                        <dd>{{ $membershipPlan->players }}</dd>
                                    </div>
                                @endif
                                <div>
                                    <dt>Expiry</dt>
                                    <dd>{{ $membershipPlan->expiry_date?->format('M j, Y') ?? 'No expiry' }}</dd>
                                </div>
                            </dl>

                            <section class="membership-card-members" aria-label="Membership members">
                                <h3>Members <span>({{ $currentMembersCount }})</span></h3>
                                @if ($currentMembersCount > 0)
                                    <ul>
                                        @foreach ($membershipPlan->memberships as $membership)
                                            @if ($membership->user)
                                                <li>{{ $membership->user->name }}</li>
                                            @endif
                                        @endforeach
                                        @if ($currentMembersCount > $membershipPlan->memberships->count())
                                            <li class="membership-card-more">+{{ $currentMembersCount - $membershipPlan->memberships->count() }} more</li>
                                        @endif
                                    </ul>
                                @else
                                    <p>No members yet</p>
                                @endif
                            </section>

                            <div class="membership-card-actions">
                                <button
                                    type="button"
                                    class="memberships-button memberships-button-secondary membership-edit-button"
                                    data-plan-id="{{ $planData['id'] }}"
                                    data-type="{{ $planData['type'] }}"
                                    data-title="{{ $planData['title'] }}"
                                    data-description="{{ $planData['description'] }}"
                                    data-price="{{ $planData['price'] }}"
                                    data-discount-type="{{ $planData['discountType'] }}"
                                    data-discount-value="{{ $planData['discountValue'] }}"
                                    data-players="{{ $planData['players'] }}"
                                    data-expiry-date="{{ $planData['expiryDate'] }}"
                                    data-status="{{ $planData['status'] }}"
                                    data-has-members="{{ $planData['hasMembers'] ? 'true' : 'false' }}"
                                    data-update-url="{{ route($membershipUpdateRoute, ['membershipPlan' => $membershipPlan->id]) }}"
                                    aria-haspopup="dialog"
                                    aria-controls="membershipModal"
                                >Edit</button>
                                <form method="POST" action="{{ route($membershipDeactivateRoute, ['membershipPlan' => $membershipPlan->id]) }}" class="membership-deactivate-form" data-plan-name="{{ $membershipPlan->name }}">
                                    @csrf
                                    @method('PATCH')
                                    <button
                                        type="submit"
                                        class="memberships-button memberships-button-danger"
                                        @disabled($membershipPlan->status === 'inactive')
                                    >Deactivate</button>
                                </form>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif

        <div class="modal-overlay memberships-modal{{ $membershipModalHasErrors ? ' open' : '' }}" id="membershipModal" role="presentation" aria-hidden="{{ $membershipModalHasErrors ? 'false' : 'true' }}" @unless ($membershipModalHasErrors) hidden @endunless>
            <section class="modal-box memberships-modal-box" role="dialog" aria-modal="true" aria-labelledby="membershipModalTitle">
                <header class="modal-header">
                    <h2 id="membershipModalTitle">{{ $editingPlanId ? 'Edit membership plan' : 'Add membership' }}</h2>
                    <button type="button" class="modal-close" id="membershipModalClose" aria-label="Close Add membership dialog">&times;</button>
                </header>

                <form
                    method="POST"
                    action="{{ $editingPlanId && $editingPlan ? route($membershipUpdateRoute, ['membershipPlan' => $editingPlan->id]) : route($membershipStoreRoute) }}"
                    id="membershipForm"
                    data-store-url="{{ route($membershipStoreRoute) }}"
                    data-summary-url="{{ route($membershipSummaryRoute) }}"
                    data-initial-editing-plan-id="{{ $editingPlanId }}"
                    data-initial-has-members="{{ $editingPlan && (int) $editingPlan->memberships_count > 0 ? 'true' : 'false' }}"
                    data-initial-type="{{ $editingPlan?->type ?? '' }}"
                    data-initial-price="{{ $editingPlan?->price ?? '' }}"
                    data-initial-discount-type="{{ $editingPlan?->discount_type ?? '' }}"
                    data-initial-discount-value="{{ $editingPlan?->discount_value ?? '' }}"
                    data-initial-expiry-date="{{ $editingPlan?->expiry_date?->toDateString() ?? '' }}"
                >
                    @csrf
                    <input type="hidden" name="editing_plan_id" id="membershipEditingPlanId" value="{{ $editingPlanId }}">
                    <input type="hidden" name="_method" id="membershipMethodOverride" value="PUT" @disabled(! $editingPlanId)>

                    @if ($editingPlan && (int) $editingPlan->memberships_count > 0)
                        <p class="membership-members-warning" id="membershipMembersWarning">
                            This plan has member records. You will be asked to confirm before changing its type, price, or discount.
                        </p>
                    @endif

                    <div class="memberships-form-grid">
                        <div class="memberships-field">
                            <label for="membershipType">Plan type</label>
                            <select id="membershipType" name="type" required aria-invalid="{{ $errors->has('type') ? 'true' : 'false' }}">
                                <option value="" @selected($formType === '') disabled>Select Coupon or Card</option>
                                <option value="coupon" @selected($formType === 'coupon')>Coupon</option>
                                <option value="card" @selected($formType === 'card')>Card</option>
                            </select>
                            <span class="memberships-field-error" data-membership-error="type" role="alert">@error('type'){{ $message }}@enderror</span>
                        </div>

                        <div class="memberships-field">
                            <label for="membershipTitle">Title</label>
                            <input type="text" id="membershipTitle" name="title" value="{{ old('title', $editingPlan?->name) }}" maxlength="255" required aria-invalid="{{ $errors->has('title') ? 'true' : 'false' }}">
                            <span class="memberships-field-error" data-membership-error="title" role="alert">@error('title'){{ $message }}@enderror</span>
                        </div>

                        <div class="memberships-field">
                            <label for="membershipDescription">Description</label>
                            <textarea id="membershipDescription" name="description" rows="3" maxlength="5000" aria-invalid="{{ $errors->has('description') ? 'true' : 'false' }}">{{ old('description', $editingPlan?->description) }}</textarea>
                            <span class="memberships-field-error" data-membership-error="description" role="alert">@error('description'){{ $message }}@enderror</span>
                        </div>

                        <div class="memberships-field">
                            <label for="membershipPrice">Price in PHP</label>
                            <input type="number" id="membershipPrice" name="price" value="{{ old('price', $editingPlan?->price) }}" min="0" max="99999999.99" step="0.01" required aria-invalid="{{ $errors->has('price') ? 'true' : 'false' }}">
                            <span class="memberships-field-error" data-membership-error="price" role="alert">@error('price'){{ $message }}@enderror</span>
                        </div>

                        <div class="memberships-field memberships-discount-fields">
                            <div class="memberships-field">
                                <label for="membershipDiscountType">Discount type</label>
                                <select id="membershipDiscountType" name="discount_type" required aria-invalid="{{ $errors->has('discount_type') ? 'true' : 'false' }}">
                                    <option value="percentage" @selected(old('discount_type', $editingPlan?->discount_type ?? 'percentage') === 'percentage')>Percentage</option>
                                    <option value="fixed" @selected(old('discount_type', $editingPlan?->discount_type) === 'fixed')>Fixed amount off</option>
                                </select>
                                <span class="memberships-field-error" data-membership-error="discount_type" role="alert">@error('discount_type'){{ $message }}@enderror</span>
                            </div>

                            <div class="memberships-field">
                                <label for="membershipDiscountValue">Discount value</label>
                                <div class="memberships-discount-value">
                                    <input type="number" id="membershipDiscountValue" name="discount_value" value="{{ old('discount_value', $editingPlan?->discount_value) }}" min="1" max="100" step="1" required aria-invalid="{{ $errors->has('discount_value') ? 'true' : 'false' }}">
                                    <span id="membershipDiscountSuffix" aria-hidden="true">%</span>
                                </div>
                                <span class="memberships-field-error" data-membership-error="discount_value" role="alert">@error('discount_value'){{ $message }}@enderror</span>
                            </div>
                        </div>

                        <div class="memberships-field" id="membershipPlayersField" @unless ($formType === 'card') hidden @endunless>
                            <label for="membershipPlayers">Member limit</label>
                            <input type="number" id="membershipPlayers" name="players" value="{{ old('players', $editingPlan?->players) }}" min="1" max="2147483647" step="1" @if ($formType === 'card') required @endif aria-invalid="{{ $errors->has('players') ? 'true' : 'false' }}">
                            <span class="memberships-field-error" data-membership-error="players" role="alert">@error('players'){{ $message }}@enderror</span>
                        </div>

                        <div class="memberships-field">
                            <label for="membershipExpiry">Expiry</label>
                            <input type="date" id="membershipExpiry" name="expiry_date" value="{{ old('expiry_date', $editingPlan?->expiry_date?->toDateString()) }}" min="{{ now()->addDay()->toDateString() }}" @if ($formType === 'coupon') required @endif aria-invalid="{{ $errors->has('expiry_date') ? 'true' : 'false' }}">
                            <span class="memberships-field-hint" id="membershipExpiryHint">Coupons require an expiry. Cards may have no expiry.</span>
                            <span class="memberships-field-error" data-membership-error="expiry_date" role="alert">@error('expiry_date'){{ $message }}@enderror</span>
                        </div>

                        <div class="memberships-field">
                            <label for="membershipStatus">Status</label>
                            <select id="membershipStatus" name="status" required aria-invalid="{{ $errors->has('status') ? 'true' : 'false' }}">
                                <option value="active" @selected(old('status', $editingPlan?->status ?? 'active') === 'active')>Active</option>
                                <option value="inactive" @selected(old('status', $editingPlan?->status) === 'inactive')>Inactive</option>
                            </select>
                            <span class="memberships-field-error" data-membership-error="status" role="alert">@error('status'){{ $message }}@enderror</span>
                        </div>
                    </div>

                    <div class="memberships-form-actions">
                        <button type="button" class="memberships-button memberships-button-secondary" id="cancelMembershipModal">Cancel</button>
                        <button type="button" class="memberships-button memberships-button-primary" id="previewMembershipButton">Summary</button>
                    </div>
                </form>
            </section>
        </div>

        <div class="modal-overlay memberships-modal" id="membershipSummaryModal" role="presentation" aria-hidden="true" hidden>
            <section class="modal-box memberships-modal-box memberships-summary-box" role="dialog" aria-modal="true" aria-labelledby="membershipSummaryTitle" tabindex="-1">
                <header class="modal-header">
                    <h2 id="membershipSummaryTitle">Plan summary</h2>
                    <button type="button" class="modal-close" id="membershipSummaryClose" aria-label="Close membership summary">&times;</button>
                </header>

                <article class="membership-receipt" aria-label="Membership receipt">
                    <div class="membership-receipt-heading">
                        <h3 id="membershipSummaryName"></h3>
                        <p id="membershipSummaryDescription"></p>
                    </div>
                    <dl class="membership-receipt-details">
                        <div>
                            <dt>Type</dt>
                            <dd id="membershipSummaryType"></dd>
                        </div>
                        <div>
                            <dt>Price</dt>
                            <dd id="membershipSummaryPrice"></dd>
                        </div>
                        <div>
                            <dt>Discount</dt>
                            <dd id="membershipSummaryDiscount"></dd>
                        </div>
                        <div>
                            <dt>Member limit</dt>
                            <dd id="membershipSummaryPlayers">Not applicable</dd>
                        </div>
                        <div>
                            <dt>Expiry</dt>
                            <dd id="membershipSummaryExpiry">No expiry</dd>
                        </div>
                        <div>
                            <dt>Status</dt>
                            <dd id="membershipSummaryStatus"></dd>
                        </div>
                        <div>
                            <dt>Date created</dt>
                            <dd id="membershipSummaryCreated"></dd>
                        </div>
                    </dl>
                    <div class="membership-summary-qr">
                        <img id="membershipSummaryQr" alt="QR code containing plan information only" width="256" height="256" hidden>
                    </div>
                </article>

                <div class="memberships-form-actions">
                    <button type="button" class="memberships-button memberships-button-secondary" id="backToMembershipForm">Back</button>
                    <button type="button" class="memberships-button memberships-button-primary" id="confirmMembershipButton">Confirm and save</button>
                </div>
            </section>
        </div>

        <div class="toast-container" id="toastContainer" aria-live="polite"></div>
    </section>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin/memberships.js') }}?v={{ filemtime(public_path('js/admin/memberships.js')) }}" defer></script>
@endpush
