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
        <div class="memberships-giveaway-mode-backdrop" id="membershipGiveawayModeBackdrop" aria-hidden="true" hidden></div>

        <header class="memberships-header">
            <p class="memberships-header-description">
                @if ($couponsEnabled)
                    Create Coupon and Card plans. Each QR contains plan information only; it is not a redemption code.
                @else
                    Create Card plans. Each QR contains plan information only; it is not a redemption code.
                @endif
            </p>
            <div class="memberships-header-actions">
                <button type="button" class="memberships-button memberships-button-primary" id="openMembershipModal" aria-haspopup="dialog" aria-controls="membershipModal">
                    Add membership
                </button>
                <button
                    type="button"
                    class="memberships-button memberships-button-secondary memberships-giveaway-mode-toggle"
                    id="membershipGiveawayModeToggle"
                    aria-pressed="false"
                    aria-controls="membershipsPlanGrid"
                    data-giveaway-suggestions-url="{{ route($membershipGiveawaySuggestionsRoute) }}"
                    @disabled($membershipPlans->isEmpty())
                >Giveaway Coupons</button>
                <button
                    type="button"
                    class="memberships-button memberships-button-secondary memberships-filter-toggle"
                    id="membershipFiltersToggle"
                    aria-expanded="false"
                    aria-controls="membershipFiltersPanel"
                    @disabled($membershipPlans->isEmpty())
                >
                    Filter <span class="memberships-filter-count" id="membershipFilterCount" hidden>0</span>
                </button>
                <label class="memberships-sort-control" for="membershipSort">
                    <span>Sort</span>
                    <select id="membershipSort" aria-label="Sort plans" @disabled($membershipPlans->isEmpty())>
                        <option value="newest">Newest first</option>
                        <option value="name">Name A-Z</option>
                        <option value="discount">Highest discount (%, then PHP)</option>
                        <option value="expiry">Expiry soonest</option>
                    </select>
                </label>
                <div class="memberships-filter-panel" id="membershipFiltersPanel" hidden>
                    <div class="memberships-field">
                        <label for="membershipFilterType">Type</label>
                        <select id="membershipFilterType" @disabled($membershipPlans->isEmpty())>
                            <option value="all">All</option>
                            <option value="card">Card</option>
                            @if ($couponsEnabled)
                                <option value="coupon">Coupon</option>
                            @endif
                        </select>
                    </div>
                    <div class="memberships-field">
                        <label for="membershipFilterStatus">Status</label>
                        <select id="membershipFilterStatus" @disabled($membershipPlans->isEmpty())>
                            <option value="all">All</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                            <option value="expired">Expired</option>
                        </select>
                    </div>
                    <div class="memberships-field">
                        <label for="membershipFilterTitle">Title</label>
                        <input id="membershipFilterTitle" type="search" autocomplete="off" @disabled($membershipPlans->isEmpty())>
                    </div>
                    <p class="memberships-field-hint memberships-sort-hint">
                        Percentage plans sort by percent, then fixed amounts sort by PHP value.
                    </p>
                    <button type="button" class="memberships-button memberships-button-secondary memberships-filter-clear" id="membershipFiltersClear" @disabled($membershipPlans->isEmpty())>
                        Clear
                    </button>
                </div>
            </div>
        </header>

        @if ($membershipPlans->isEmpty())
            <p class="memberships-empty">No memberships have been created yet.</p>
        @else
            <span class="memberships-filter-results-count" id="membershipFilterResultsCount" aria-live="polite" aria-atomic="true"></span>
            <p class="memberships-empty memberships-no-matches" id="membershipNoMatches" hidden>
                No plans match these filters.
                <button type="button" class="memberships-button memberships-button-secondary" id="membershipNoMatchesClear">Clear</button>
            </p>
            <p class="memberships-empty memberships-no-give-plans" id="membershipNoGivePlans" hidden>
                No plans available to give.
                <button type="button" class="memberships-button memberships-button-secondary" id="membershipNoGivePlansCancel">Cancel</button>
            </p>
            <div class="memberships-giveaway-mode-panel" id="membershipGiveawayModePanel" role="region" aria-label="Giveaway mode controls" hidden>
                <p class="memberships-giveaway-mode-count" id="membershipGiveawayModeCount" role="status" aria-live="polite">0 plans selected</p>
                <div class="memberships-giveaway-mode-actions">
                    <button type="button" class="memberships-button memberships-button-secondary" id="membershipGiveawayModeCancel">Cancel</button>
                    <button type="button" class="memberships-button memberships-button-primary" id="membershipGiveawayModeConfirm" aria-haspopup="dialog" aria-controls="membershipGiveawayModal" disabled>Give selected</button>
                </div>
            </div>
            <div class="memberships-grid" id="membershipsPlanGrid">
                @foreach ($membershipPlans as $membershipPlan)
                    @php
                        $currentMembersCount = (int) $membershipPlan->current_members_count;
                        $planExpiryDate = $membershipPlan->expiry_date?->toDateString();
                        $canGivePlan = in_array($membershipPlan->type, ['card', 'coupon'], true)
                            && ($planExpiryDate === null || $planExpiryDate >= now('Asia/Manila')->toDateString());
                        $canGivePlan = $canGivePlan
                            && ($membershipPlan->type !== 'coupon' || ($couponsEnabled && $membershipPlan->status === 'active'));
                        $modalMembers = $membershipPlan->memberships
                            ->map(fn ($membership) => $membership->user?->name)
                            ->filter()
                            ->values();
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
                    <article
                        @class([
                        'membership-card',
                        'membership-card--coupon' => $membershipPlan->type === 'coupon',
                        'membership-card--card' => $membershipPlan->type === 'card',
                        'membership-card--unset' => $membershipPlan->type === null,
                        'membership-card--inactive' => $membershipPlan->status === 'inactive' && $membershipPlan->expiry_status !== 'expired',
                        'membership-card--expiring-soon' => $membershipPlan->expiry_status === 'expiring-soon',
                        'membership-card--expired' => $membershipPlan->expiry_status === 'expired',
                    ])
                        data-plan-id="{{ $planData['id'] }}"
                        data-type="{{ $planData['type'] }}"
                        data-name="{{ $planData['title'] }}"
                        data-title="{{ $planData['title'] }}"
                        data-description="{{ $planData['description'] }}"
                        data-price="{{ $planData['price'] }}"
                        data-discount-type="{{ $planData['discountType'] }}"
                        data-discount-value="{{ $planData['discountValue'] }}"
                        data-created="{{ $membershipPlan->created_at?->format('Y-m-d H:i:s.u') ?? '' }}"
                        data-players="{{ $planData['players'] }}"
                        data-expiry-date="{{ $planData['expiryDate'] }}"
                        data-expiry-status="{{ $membershipPlan->expiry_status }}"
                        data-expiry-days="{{ $membershipPlan->expiry_days_remaining ?? '' }}"
                        data-expiry-label="{{ $membershipPlan->expiry_status_label }}"
                        data-status="{{ $planData['status'] }}"
                        data-status-label="{{ $membershipPlan->status_badge_label }}"
                        data-members-count="{{ $currentMembersCount }}"
                        data-members="{{ $modalMembers->toJson() }}"
                        data-has-members="{{ $planData['hasMembers'] ? 'true' : 'false' }}"
                        data-update-url="{{ route($membershipUpdateRoute, ['membershipPlan' => $membershipPlan->id]) }}"
                        data-deactivate-url="{{ route($membershipDeactivateRoute, ['membershipPlan' => $membershipPlan->id]) }}"
                        data-delete-url="{{ route($membershipDestroyRoute, ['membershipPlan' => $membershipPlan->id]) }}"
                    >
                        <button class="membership-card-details-trigger" type="button" aria-label="View details for {{ $membershipPlan->name }}" aria-haspopup="dialog" aria-controls="membershipDetailsModal"></button>
                        <span
                            class="membership-status-dot membership-card-status-dot membership-status-dot--{{ $membershipPlan->expiry_status }}"
                            role="img"
                            aria-label="{{ $membershipPlan->expiry_status_label }}"
                            title="{{ $membershipPlan->expiry_status_label }}"
                        ></span>
                        @if ($membershipPlan->type === 'coupon')
                            <span class="membership-type-icon-box membership-type-icon-box--coupon" aria-hidden="true">
                                <svg class="membership-type-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M4 5h16v4a3 3 0 0 0 0 6v4H4v-4a3 3 0 0 0 0-6V5Z"></path>
                                    <path d="M13 8v1m0 3v1m0 3v1"></path>
                                </svg>
                            </span>
                        @elseif ($membershipPlan->type === 'card')
                            <span class="membership-type-icon-box membership-type-icon-box--card" aria-hidden="true">
                                <svg class="membership-type-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="5" width="18" height="14" rx="2"></rect>
                                    <path d="M3 10h18M7 15h3"></path>
                                </svg>
                            </span>
                        @endif
                        <div class="membership-card-qr">
                            <img
                                src="data:image/svg+xml;base64,{{ base64_encode($membershipPlan->qr_svg) }}"
                                alt=""
                                width="256"
                                height="256"
                            >
                        </div>
                        <span class="membership-card-divider" aria-hidden="true"></span>

                        <div class="membership-card-content">
                            <div class="membership-card-title-row">
                                <h2 class="membership-card-title">{{ $membershipPlan->name }}</h2>
                                @if ($membershipPlan->status === 'inactive' && $membershipPlan->expiry_status !== 'expired')
                                    <span class="membership-card-inactive-label">Inactive</span>
                                @endif
                            </div>
                            <p class="membership-card-discount">
                                {{ \App\Support\MembershipPlanDiscountLabel::format($membershipPlan) }}
                            </p>
                            <p class="membership-card-expiry">
                                @if ($membershipPlan->expiry_status === 'expiring-soon')
                                    <svg class="membership-card-expiry-icon" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <circle cx="8" cy="8" r="6"></circle>
                                        <path d="M8 4.5V8l2.25 1.5"></path>
                                    </svg>
                                @endif
                                <span>{{ $membershipPlan->expiry_date?->format('M j, Y') ?? 'No expiry' }}</span>
                            </p>
                            @if ($membershipPlan->type === 'card')
                                <div class="membership-card-decorations" aria-hidden="true">
                                    <span class="membership-card-decorations-chip">
                                        <svg viewBox="0 0 32 22" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round">
                                            <rect x="1" y="1" width="30" height="20" rx="4"></rect>
                                            <path d="M11 1v20M21 1v20M1 8h10m0 6h10m0-6h10"></path>
                                        </svg>
                                    </span>
                                    <svg class="membership-card-decorations-contactless" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round">
                                        <path d="M6 7a4 4 0 0 1 0 6"></path>
                                        <path d="M9 4a8 8 0 0 1 0 12"></path>
                                        <path d="M12 2a11 11 0 0 1 0 16"></path>
                                    </svg>
                                    <span class="membership-card-wordmark">SIDE HOUSE</span>
                                </div>
                            @endif
                        </div>
                        @if ($canGivePlan)
                            <button
                                class="memberships-button memberships-button-secondary membership-card-giveaway-trigger"
                                type="button"
                                data-giveaway-preview-url="{{ route($membershipGiveawayPreviewRoute, ['membershipPlan' => $membershipPlan->id]) }}"
                                data-giveaway-url="{{ route($membershipGiveawayRoute, ['membershipPlan' => $membershipPlan->id]) }}"
                                data-giveaway-suggestions-url="{{ route($membershipGiveawaySuggestionsRoute) }}"
                                data-card-name="{{ $membershipPlan->name }}"
                                data-plan-type="{{ $membershipPlan->type }}"
                                aria-haspopup="dialog"
                                aria-controls="membershipGiveawayModal"
                                aria-label="Give {{ $membershipPlan->name }} {{ $membershipPlan->type === 'coupon' ? 'coupon' : 'membership card' }}"
                            >Give {{ $membershipPlan->type === 'coupon' ? 'coupon' : 'card' }}</button>
                        @endif
                        @if ($membershipPlan->expiry_status === 'expired')
                            <span class="membership-card-expired-overlay" aria-hidden="true"><span>EXPIRED</span></span>
                        @endif
                    </article>
                @endforeach
            </div>
        @endif

        <div class="modal-overlay memberships-modal memberships-details-modal" id="membershipDetailsModal" role="presentation" aria-hidden="true" hidden>
            <section class="modal-box memberships-modal-box memberships-details-box" role="dialog" aria-modal="true" aria-labelledby="membershipDetailsTitle" tabindex="-1">
                <header class="modal-header">
                    <h2 id="membershipDetailsTitle">Plan details</h2>
                    <button type="button" class="modal-close" id="membershipDetailsClose" aria-label="Close plan details">&times;</button>
                </header>

                <div class="membership-details-layout">
                    <div class="membership-details-information">
                        <p class="membership-details-type" id="membershipDetailsType">Set type</p>
                        <h3 class="membership-details-name" id="membershipDetailsName"></h3>
                        <p class="membership-details-description" id="membershipDetailsDescription"></p>
                        <dl class="membership-details-list">
                            <div><dt>Discount</dt><dd id="membershipDetailsDiscount"></dd></div>
                            <div id="membershipDetailsPriceRow"><dt>Price</dt><dd id="membershipDetailsPrice"></dd></div>
                            <div><dt>Member limit</dt><dd id="membershipDetailsPlayers"></dd></div>
                            <div><dt>Expiry</dt><dd id="membershipDetailsExpiry"></dd></div>
                            <div>
                                <dt>Status</dt>
                                <dd id="membershipDetailsStatus">
                                    <span class="membership-status-dot membership-status-dot--active" id="membershipDetailsStatusDot" role="img" aria-label="Active" title="Active"></span>
                                    <span id="membershipDetailsStatusLabel">Active</span>
                                </dd>
                            </div>
                        </dl>
                        <section class="membership-details-members" aria-labelledby="membershipDetailsMembersHeading">
                            <h4 id="membershipDetailsMembersHeading">Members <span id="membershipDetailsMembersCount"></span></h4>
                            <ul id="membershipDetailsMembers"></ul>
                            <p id="membershipDetailsNoMembers" hidden>No members yet</p>
                        </section>
                    </div>
                    <div class="membership-details-qr">
                        <img id="membershipDetailsQr" alt="QR code containing plan information only" width="256" height="256">
                    </div>
                </div>

                <div class="memberships-form-actions membership-details-actions">
                    <button type="button" class="memberships-button memberships-button-secondary" id="membershipDetailsEdit">Edit</button>
                    <button type="button" class="memberships-button memberships-button-danger" id="membershipDetailsDelete">Delete</button>
                    <form method="POST" id="membershipDetailsDeactivateForm" class="membership-deactivate-form">
                        @csrf
                        @method('PATCH')
                        <button type="submit" class="memberships-button memberships-button-danger" id="membershipDetailsDeactivate">Deactivate</button>
                    </form>
                    <button type="button" class="memberships-button memberships-button-primary" id="membershipDetailsReactivate" hidden>Reactivate</button>
                </div>
            </section>
        </div>

        <div class="modal-overlay memberships-modal membership-plan-confirm-modal" id="membershipDeactivateConfirmModal" role="presentation" aria-hidden="true" hidden>
            <section class="modal-box memberships-modal-box membership-plan-confirm-box" role="alertdialog" aria-modal="true" aria-labelledby="membershipDeactivateConfirmTitle" aria-describedby="membershipDeactivateConfirmDescription" tabindex="-1">
                <header class="modal-header">
                    <h2 id="membershipDeactivateConfirmTitle">Deactivate plan?</h2>
                </header>
                <p class="membership-plan-confirm-name" id="membershipDeactivateConfirmName"></p>
                <p class="membership-plan-confirm-description" id="membershipDeactivateConfirmDescription">Existing member records will be kept.</p>
                <div class="membership-plan-confirm-actions">
                    <button type="button" class="memberships-button memberships-button-secondary" id="membershipDeactivateConfirmCancel" data-plan-confirm-cancel>Cancel</button>
                    <button type="button" class="memberships-button memberships-button-danger" id="membershipDeactivateConfirmAction">Deactivate</button>
                </div>
            </section>
        </div>

        <div class="modal-overlay memberships-modal membership-plan-confirm-modal" id="membershipDeleteConfirmModal" role="presentation" aria-hidden="true" hidden>
            <section class="modal-box memberships-modal-box membership-plan-confirm-box" role="alertdialog" aria-modal="true" aria-labelledby="membershipDeleteConfirmTitle" aria-describedby="membershipDeleteConfirmDescription" tabindex="-1">
                <header class="modal-header">
                    <h2 id="membershipDeleteConfirmTitle">Delete plan permanently?</h2>
                </header>
                <p class="membership-plan-confirm-name" id="membershipDeleteConfirmName"></p>
                <p class="membership-plan-confirm-description" id="membershipDeleteConfirmDescription">This cannot be undone.</p>
                <p class="membership-plan-confirm-error" id="membershipDeleteConfirmError" role="alert" hidden></p>
                <div class="membership-plan-confirm-actions">
                    <button type="button" class="memberships-button memberships-button-secondary" id="membershipDeleteConfirmCancel" data-plan-confirm-cancel>Cancel</button>
                    <form id="membershipDetailsDeleteForm" method="POST" class="membership-plan-confirm-delete-form">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="memberships-button memberships-button-danger" id="membershipDeleteConfirmAction">Delete</button>
                    </form>
                </div>
            </section>
        </div>

        <div class="modal-overlay memberships-modal" id="membershipGiveawayModal" role="presentation" aria-hidden="true" hidden>
            <section class="modal-box memberships-modal-box memberships-giveaway-box" role="dialog" aria-modal="true" aria-labelledby="membershipGiveawayTitle" tabindex="-1">
                <header class="modal-header">
                    <h2 id="membershipGiveawayTitle">Give membership</h2>
                    <button type="button" class="modal-close" id="membershipGiveawayClose" aria-label="Close give membership dialog">&times;</button>
                </header>

                <form
                    id="membershipGiveawayForm"
                    data-list-url="{{ route($membershipGiveawayListRoute) }}"
                    data-multi-preview-url="{{ route($membershipMultiGiveawayPreviewRoute) }}"
                    data-multi-give-url="{{ route($membershipMultiGiveawayRoute) }}"
                >
                    @csrf
                    <section class="memberships-giveaway-selected-plans" id="membershipGiveawaySelectedPlanList" aria-labelledby="membershipGiveawaySelectedPlanHeading" hidden>
                        <h3 id="membershipGiveawaySelectedPlanHeading">Selected plans</h3>
                        <ul id="membershipGiveawaySelectedPlans"></ul>
                    </section>
                    <div class="memberships-form-grid" data-giveaway-inputs>
                        <div class="memberships-field">
                            <div class="memberships-giveaway-recipient-heading">
                                <label for="membershipGiveawayMode">Recipients</label>
                                <button
                                    type="button"
                                    class="memberships-button memberships-button-secondary memberships-giveaway-list-toggle"
                                    id="membershipGiveawayListToggle"
                                    aria-expanded="false"
                                    aria-controls="membershipGiveawayListPanel"
                                >Show list</button>
                            </div>
                            <select id="membershipGiveawayMode" name="mode">
                                <option value="selected">Selected customers by email</option>
                                <option value="all">All customers</option>
                            </select>
                        </div>
                        <div class="memberships-field memberships-giveaway-email-field" data-giveaway-emails-field>
                            <section
                                class="memberships-giveaway-list-panel"
                                id="membershipGiveawayListPanel"
                                aria-labelledby="membershipGiveawayListHeading"
                                hidden
                            >
                                <header class="memberships-giveaway-list-header">
                                    <h3 id="membershipGiveawayListHeading">Giveaway List</h3>
                                    <p class="memberships-giveaway-list-as-of" id="membershipGiveawayListAsOf"></p>
                                </header>
                                <p class="memberships-giveaway-list-status" id="membershipGiveawayListStatus" role="status" aria-live="polite"></p>
                                <p class="memberships-giveaway-list-limit" id="membershipGiveawayListLimit" role="alert" hidden></p>
                                <div class="memberships-giveaway-list-categories" id="membershipGiveawayListCategories"></div>
                            </section>
                            <div class="memberships-giveaway-email-list" id="membershipGiveawayEmailList" data-giveaway-email-list>
                                <div class="memberships-giveaway-email-row" data-giveaway-email-row>
                                    <label for="membershipGiveawayEmail0">Customer email 1</label>
                                    <div class="memberships-giveaway-email-control">
                                        <input
                                            id="membershipGiveawayEmail0"
                                            type="email"
                                            name="emails[]"
                                            autocomplete="off"
                                            role="combobox"
                                            aria-autocomplete="list"
                                            aria-expanded="false"
                                            aria-controls="membershipGiveawaySuggestions0"
                                            aria-describedby="membershipGiveawayEmailError0"
                                            data-giveaway-email-input
                                        >
                                        <ul
                                            class="memberships-giveaway-suggestions"
                                            id="membershipGiveawaySuggestions0"
                                            role="listbox"
                                            aria-label="Customer suggestions"
                                            hidden
                                        ></ul>
                                    </div>
                                    <p class="memberships-field-error memberships-giveaway-email-error" id="membershipGiveawayEmailError0" data-giveaway-email-error role="alert"></p>
                                </div>
                            </div>
                            <button type="button" class="memberships-button memberships-button-secondary memberships-giveaway-add-email" id="membershipGiveawayAddEmail">
                                Add email
                            </button>
                            <span class="memberships-field-hint">Enter one customer email per field. Empty fields are ignored.</span>
                        </div>
                        <div class="memberships-field">
                            <label for="membershipGiveawayExpiry">Optional expiry date</label>
                            <input id="membershipGiveawayExpiry" name="expires_at" type="date">
                            <span class="memberships-field-hint">The card keeps its normal term unless you choose an earlier date.</span>
                        </div>
                    </div>

                    <p class="memberships-giveaway-error" id="membershipGiveawayError" role="alert" hidden></p>
                    <section class="memberships-giveaway-confirmation" id="membershipGiveawayConfirmation" aria-live="polite" hidden>
                        <p id="membershipGiveawaySummary"></p>
                        <p id="membershipGiveawayPreflight" class="memberships-field-hint"></p>
                        <ul class="memberships-giveaway-review-pairs" id="membershipGiveawayReviewPairs" aria-label="Giveaway recipients" hidden></ul>
                    </section>
                    <p class="memberships-giveaway-result" id="membershipGiveawayResult" role="status" aria-live="polite" hidden></p>

                    <div class="memberships-form-actions">
                        <button type="button" class="memberships-button memberships-button-secondary" id="membershipGiveawayCancel">Cancel</button>
                        <button type="button" class="memberships-button memberships-button-secondary" id="membershipGiveawayEdit" hidden>Change details</button>
                        <button type="button" class="memberships-button memberships-button-primary" id="membershipGiveawayReview">Review giveaway</button>
                        <button type="button" class="memberships-button memberships-button-primary memberships-giveaway-confirm-button" id="membershipGiveawayConfirm" hidden>Confirm</button>
                    </div>
                </form>
            </section>
        </div>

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
                                <option value="" @selected($formType === '') disabled>{{ $couponsEnabled ? 'Select Coupon or Card' : 'Select Card' }}</option>
                                @if ($couponsEnabled)
                                    <option value="coupon" @selected($formType === 'coupon')>Coupon</option>
                                @endif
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

                        <div class="memberships-field" id="membershipPriceField">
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
                            <input type="date" id="membershipExpiry" name="expiry_date" value="{{ old('expiry_date', $editingPlan?->expiry_date?->toDateString()) }}" min="{{ $formType === 'coupon' ? now('Asia/Manila')->toDateString() : now('Asia/Manila')->addDay()->toDateString() }}" data-min-date="{{ now('Asia/Manila')->toDateString() }}" aria-invalid="{{ $errors->has('expiry_date') ? 'true' : 'false' }}">
                            <span class="memberships-field-hint" id="membershipExpiryHint">{{ $formType === 'coupon' ? 'Leave empty for no expiry.' : 'Cards may have no expiry.' }}</span>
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
                        <div id="membershipSummaryPriceRow">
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
