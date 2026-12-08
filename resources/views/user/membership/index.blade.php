@extends('layouts.user')

@section('title', 'Membership | Side House')
@section('page-title', 'Memberships')
@section('page-class', 'user-membership-page')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/user/membership.css') }}?v={{ filemtime(public_path('css/user/membership.css')) }}">
@endpush

@section('content')
    <div class="membership-page">
        @if (! $profile && $activeCards->isNotEmpty())
            <section class="membership-gifted-cards" aria-labelledby="membership-gifted-cards-title">
                <div class="membership-gifted-cards-heading">
                    <div>
                        <p class="membership-eyebrow">Card received</p>
                        <h2 id="membership-gifted-cards-title">Your gifted membership card</h2>
                    </div>
                </div>
                <p class="membership-modal-description">Your card is active and will discount standard court bookings. Complete your member profile to access community features.</p>
                <div class="membership-gifted-card-grid">
                    @foreach ($activeCards as $activeCard)
                        <article class="membership-card-preview membership-gifted-card" aria-label="Gifted {{ $activeCard->plan->name }} membership card">
                            <div class="membership-card-preview-heading">
                                <span class="membership-card-chip" aria-hidden="true">
                                    <svg viewBox="0 0 24 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round">
                                        <rect x="1" y="1" width="22" height="18" rx="4"/>
                                        <path d="M7 6a5 5 0 0 1 0 8M10 4a8 8 0 0 1 0 12"/>
                                    </svg>
                                </span>
                                <span class="membership-card-tile-type">Gifted card</span>
                            </div>
                            <h4>{{ $activeCard->plan->name }}</h4>
                            <p class="membership-card-preview-discount">{{ $activeCard->discount_label }}</p>
                            <p class="membership-card-tile-validity">{{ $activeCard->expiry_label }}</p>
                            <p class="membership-card-tile-wordmark">Side House</p>
                            <img class="membership-card-preview-qr" src="data:image/svg+xml;base64,{{ $activeCard->qr_svg_base64 }}" alt="QR code containing Card plan information only" width="220" height="220">
                            <p class="membership-card-qr-note">Plan information only; this is not a payment code.</p>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($showHeldCoupons)
            <section class="membership-held-coupons" aria-labelledby="membership-held-coupons-title">
                <div class="membership-held-coupons-heading">
                    <div>
                        <p class="membership-eyebrow">Given to you</p>
                        <h2 id="membership-held-coupons-title">Held coupons</h2>
                    </div>
                </div>

                @if ($heldCoupons->isEmpty())
                    <p class="membership-held-coupons-empty">You do not have any coupons yet.</p>
                @else
                    <div class="membership-held-coupon-grid">
                        @foreach ($heldCoupons as $heldCoupon)
                            <article class="membership-held-coupon">
                                <div class="membership-held-coupon-heading">
                                    <h3>{{ $heldCoupon->plan->name }}</h3>
                                    <span
                                        class="membership-held-coupon-status membership-held-coupon-status--{{ $heldCoupon->display_status }}"
                                        data-coupon-status="{{ $heldCoupon->display_status }}"
                                    >{{ $heldCoupon->status_label }}</span>
                                </div>
                                <p class="membership-held-coupon-discount">{{ $heldCoupon->discount_label }}</p>
                                <p class="membership-held-coupon-expiry">{{ $heldCoupon->expiry_label }}</p>
                            </article>
                        @endforeach
                    </div>
                @endif
            </section>
        @endif

        @if ($profile)
            <div class="membership-perks-row">
                <p class="membership-eyebrow">Your membership</p>
                <div class="membership-header-actions">
                    @if ($canEditMembershipProfile)
                        <button class="membership-button membership-button-secondary membership-perks-button" type="button" data-active-discounts-open aria-haspopup="dialog" aria-controls="activeDiscountsModal">
                            Active discount
                        </button>
                    @endif
                    <button class="membership-button membership-perks-button" type="button" data-membership-perks-open aria-haspopup="dialog" aria-controls="membershipPerksModal">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m12 3 2.2 5.3L20 10l-5.8 1.7L12 17l-2.2-5.3L4 10l5.8-1.7L12 3Z"/>
                            <path d="m19 16 .9 2.1L22 19l-2.1.9L19 22l-.9-2.1L16 19l2.1-.9L19 16Z"/>
                        </svg>
                        Buy perks
                    </button>
                </div>
            </div>
            <section class="membership-summary" aria-labelledby="membership-summary-title">
                <div class="membership-summary-heading">
                    <span class="membership-summary-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 3 19 6v5c0 4.5-2.8 8-7 10-4.2-2-7-5.5-7-10V6l7-3Z"/>
                            <path d="m9 12 2 2 4-4"/>
                        </svg>
                    </span>
                    <div>
                        <p class="membership-eyebrow">Status</p>
                        <h2 id="membership-summary-title">{{ $rankLabels[$profile->rank] ?? ucfirst($profile->rank) }}</h2>
                    </div>
                    @if ($canEditMembershipProfile)
                        <button class="membership-button membership-button-secondary membership-edit-button" type="button" data-profile-edit aria-haspopup="dialog" aria-controls="membershipProfileEditModal">Edit</button>
                    @endif
                </div>

                <div class="membership-preferences">
                    <section class="membership-preference" aria-labelledby="membership-skill-title">
                        <h3 id="membership-skill-title">Skill level</h3>
                        <span class="membership-chip">{{ $skillLevels[$profile->skill_level] ?? ucfirst($profile->skill_level) }}</span>
                    </section>
                    <section class="membership-preference" aria-labelledby="membership-days-title">
                        <h3 id="membership-days-title">Playing days</h3>
                        <div class="membership-chips">
                            @foreach ($profile->days as $day)
                                <span class="membership-chip">{{ $playingDays[$day->weekday] ?? '' }}</span>
                            @endforeach
                        </div>
                    </section>
                </div>
            </section>

            <div class="membership-modal-overlay" id="membershipPerksModal" role="presentation" aria-hidden="true" aria-busy="false" hidden>
                <section class="membership-modal membership-perks-modal" role="dialog" aria-modal="true" aria-labelledby="membership-perks-title" aria-describedby="membership-perks-description">
                    <header class="membership-modal-header">
                        <div>
                            <p class="membership-eyebrow">Side House community</p>
                            <h2 id="membership-perks-title">Buy perks</h2>
                        </div>
                        <button class="membership-modal-close" type="button" data-membership-perks-close aria-label="Close Buy perks">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                <path d="m6 6 12 12M18 6 6 18"/>
                            </svg>
                        </button>
                    </header>
                    <p class="membership-modal-description" id="membership-perks-description">Explore Card plans and their benefits.</p>
                    <p class="membership-perks-error" id="membershipPerksError" role="alert" aria-live="assertive" hidden></p>

                    <div class="membership-perks-view" data-perks-view="list">
                        @if ($cardPlans->isEmpty())
                            <p class="membership-perks-empty">No perks are available to buy right now.</p>
                        @else
                            <div class="membership-card-grid">
                                @foreach ($cardPlans as $cardPlan)
                                    <button
                                        class="membership-card-tile"
                                        type="button"
                                        data-card-plan-open
                                        data-plan-id="{{ $cardPlan->id }}"
                                        aria-label="View {{ $cardPlan->name }} card details"
                                    >
                                        <span class="membership-card-tile-top">
                                            <span class="membership-card-chip" aria-hidden="true">
                                                <svg viewBox="0 0 24 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round">
                                                    <rect x="1" y="1" width="22" height="18" rx="4"/>
                                                    <path d="M7 6a5 5 0 0 1 0 8M10 4a8 8 0 0 1 0 12"/>
                                                </svg>
                                            </span>
                                            <span class="membership-card-tile-type">Card</span>
                                            @if ($cardPlan->is_owned)
                                                <span class="membership-card-owned-badge">Owned</span>
                                            @endif
                                        </span>
                                        <span class="membership-card-tile-name">{{ $cardPlan->name }}</span>
                                        <span class="membership-card-tile-discount">{{ $cardPlan->discount_label }}</span>
                                        <span class="membership-card-tile-validity">{{ $cardPlan->validity_label }}</span>
                                        <span class="membership-card-tile-wordmark">Side House</span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    @foreach ($cardPlans as $cardPlan)
                        <section
                            class="membership-perks-view membership-card-plan-view"
                            data-perks-view="details"
                            data-plan-id="{{ $cardPlan->id }}"
                            aria-labelledby="membership-card-details-title-{{ $cardPlan->id }}"
                            hidden
                        >
                            <button class="membership-perks-back" type="button" data-card-plan-back aria-label="Back to card plans">
                                <span aria-hidden="true">←</span> Back to cards
                            </button>
                            <p class="membership-eyebrow">Card details</p>
                            <h3 class="membership-card-view-title" id="membership-card-details-title-{{ $cardPlan->id }}" data-perks-view-heading tabindex="-1">{{ $cardPlan->name }}</h3>
                            <dl class="membership-card-facts">
                                <div>
                                    <dt>Discount</dt>
                                    <dd>{{ $cardPlan->discount_label }}</dd>
                                </div>
                                <div>
                                    <dt>Validity</dt>
                                    <dd>{{ $cardPlan->validity_label }}</dd>
                                </div>
                                <div>
                                    <dt>Price</dt>
                                    <dd>₱{{ number_format((float) $cardPlan->price, 2) }}</dd>
                                </div>
                                <div>
                                    <dt>Applies to</dt>
                                    <dd>Standard court bookings</dd>
                                </div>
                            </dl>
                            @if ($cardPlan->is_owned)
                                <p class="membership-card-sale-note" role="status">Owned</p>
                            @elseif ($cardPlan->online_purchase_available)
                                <button
                                    class="membership-button membership-card-acquire"
                                    type="button"
                                    data-card-plan-acquire
                                    data-preview-url="{{ route('user.membership.card-purchase-preview', ['membershipPlan' => $cardPlan->id]) }}"
                                    aria-label="Acquire {{ $cardPlan->name }}"
                                >Acquire</button>
                            @else
                                <p class="membership-card-sale-note" role="status">{{ $cardPlan->online_purchase_unavailable_label }}</p>
                            @endif
                        </section>

                        @if ($cardPlan->online_purchase_available)
                            <section
                                class="membership-perks-view membership-card-plan-view membership-card-preview-view"
                                data-perks-view="preview"
                                data-plan-id="{{ $cardPlan->id }}"
                                aria-labelledby="membership-card-preview-title-{{ $cardPlan->id }}"
                                hidden
                            >
                                <button class="membership-perks-back" type="button" data-card-plan-preview-back aria-label="Back to card details">
                                    <span aria-hidden="true">←</span> Back to details
                                </button>
                                <h3 class="membership-card-view-title" id="membership-card-preview-title-{{ $cardPlan->id }}" data-perks-view-heading tabindex="-1">Card purchase preview</h3>

                                <article class="membership-card-preview" aria-label="Card plan information">
                                    <div class="membership-card-preview-heading">
                                        <span class="membership-card-chip" aria-hidden="true">
                                            <svg viewBox="0 0 24 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round">
                                                <rect x="1" y="1" width="22" height="18" rx="4"/>
                                                <path d="M7 6a5 5 0 0 1 0 8M10 4a8 8 0 0 1 0 12"/>
                                            </svg>
                                        </span>
                                        <span class="membership-card-tile-type">Card</span>
                                    </div>
                                    <h4 data-preview-field="name">{{ $cardPlan->name }}</h4>
                                    <p class="membership-card-preview-discount" data-preview-field="discount">{{ $cardPlan->discount_label }}</p>
                                    <p class="membership-card-tile-validity" data-preview-field="validity">{{ $cardPlan->validity_label }}</p>
                                    <p class="membership-card-tile-wordmark">Side House</p>
                                    <img
                                        class="membership-card-preview-qr"
                                        data-preview-field="qr"
                                        alt="QR code containing plan information only"
                                        width="220"
                                        height="220"
                                        hidden
                                    >
                                    <p class="membership-card-qr-note">Plan information only; this is not a payment code.</p>
                                </article>

                                <section class="membership-preview-section" aria-labelledby="membership-preview-details-{{ $cardPlan->id }}">
                                    <h4 id="membership-preview-details-{{ $cardPlan->id }}">Discount details</h4>
                                    <dl class="membership-card-facts">
                                        <div>
                                            <dt>Discount</dt>
                                            <dd data-preview-field="discount">{{ $cardPlan->discount_label }}</dd>
                                        </div>
                                        <div>
                                            <dt>Validity</dt>
                                            <dd data-preview-field="validity">{{ $cardPlan->validity_label }}</dd>
                                        </div>
                                        <div>
                                            <dt>Price</dt>
                                            <dd data-preview-field="plan-price">₱{{ number_format((float) $cardPlan->price, 2) }}</dd>
                                        </div>
                                        <div>
                                            <dt>Applies to</dt>
                                            <dd>Standard court bookings</dd>
                                        </div>
                                        <div class="membership-card-fact-wide">
                                            <dt>Not covered</dt>
                                            <dd>Equipment and open play prices</dd>
                                        </div>
                                    </dl>
                                </section>

                                <section class="membership-preview-section" aria-labelledby="membership-preview-credits-{{ $cardPlan->id }}">
                                    <h4 id="membership-preview-credits-{{ $cardPlan->id }}">Credits</h4>
                                    <p class="membership-preview-balance">
                                        Spendable balance: <strong data-preview-field="balance">₱0.00</strong>
                                    </p>
                                    <p class="membership-preview-balance-breakdown">
                                        Given <span data-preview-field="given-balance">₱0.00</span>
                                        <span aria-hidden="true">·</span>
                                        Reserved <span data-preview-field="reserved-balance">₱0.00</span>
                                    </p>
                                    <label class="membership-credit-toggle">
                                        <input type="checkbox" data-preview-field="use-credits" checked>
                                        <span>Use credits</span>
                                    </label>
                                    <p class="membership-preview-credit-total">
                                        Credits to apply: <strong data-preview-field="credits-applied">₱0.00</strong>
                                    </p>
                                </section>

                                <section class="membership-preview-section membership-preview-summary" aria-labelledby="membership-preview-summary-{{ $cardPlan->id }}">
                                    <h4 id="membership-preview-summary-{{ $cardPlan->id }}">Final summary</h4>
                                    <dl class="membership-card-facts">
                                        <div>
                                            <dt>Card price</dt>
                                            <dd data-preview-field="checkout-price">₱0.00</dd>
                                        </div>
                                        <div>
                                            <dt>Credits applied</dt>
                                            <dd data-preview-field="summary-credits">−₱0.00</dd>
                                        </div>
                                        <div>
                                            <dt>Total to pay</dt>
                                            <dd data-preview-field="amount-due">₱0.00</dd>
                                        </div>
                                        <div>
                                            <dt>Buyer</dt>
                                            <dd data-preview-field="buyer">{{ $profile->contact_name }}</dd>
                                        </div>
                                    </dl>
                                    <p class="membership-card-checkout-note" data-preview-field="rounding-note" hidden></p>
                                    <p class="membership-card-checkout-note" data-preview-field="minimum-warning" role="status" hidden></p>
                                    <button
                                        class="membership-button membership-card-confirm"
                                        type="button"
                                        data-card-plan-confirm
                                        data-plan-id="{{ $cardPlan->id }}"
                                        data-purchase-url="{{ route('user.membership.card-purchases.store') }}"
                                        aria-label="Continue to payment for {{ $cardPlan->name }}"
                                    >Continue to payment</button>
                                </section>
                            </section>
                        @endif
                    @endforeach
                </section>
            </div>

            @if ($canEditMembershipProfile)
                <div class="membership-modal-overlay" id="activeDiscountsModal" role="presentation" aria-hidden="true" aria-busy="false" hidden>
                    <section class="membership-modal membership-perks-modal" role="dialog" aria-modal="true" aria-labelledby="active-discounts-title" aria-describedby="active-discounts-description">
                        <header class="membership-modal-header">
                            <div>
                                <p class="membership-eyebrow">Your benefits</p>
                                <h2 id="active-discounts-title">Active discount</h2>
                            </div>
                            <button class="membership-modal-close" type="button" data-active-discounts-close aria-label="Close Active discount">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                    <path d="m6 6 12 12M18 6 6 18"/>
                                </svg>
                            </button>
                        </header>
                        <p class="membership-modal-description" id="active-discounts-description">View and manage the membership Cards linked to your account.</p>
                        <p class="membership-perks-error" data-active-discounts-error role="alert" aria-live="assertive" hidden></p>

                        <div class="membership-perks-view" data-active-cards-view="list">
                            @if ($customerCards->isEmpty())
                                <p class="membership-perks-empty">No membership Cards yet. Buy perks to get one.</p>
                            @else
                                <div class="membership-card-grid">
                                    @foreach ($customerCards as $customerCard)
                                        <button class="membership-card-tile" type="button" data-active-card-open data-membership-id="{{ $customerCard->id }}" aria-label="View {{ $customerCard->status_label }} {{ $customerCard->plan->name }} card details">
                                            <span class="membership-card-tile-top">
                                                <span class="membership-card-chip" aria-hidden="true">
                                                    <svg viewBox="0 0 24 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round">
                                                        <rect x="1" y="1" width="22" height="18" rx="4"/>
                                                        <path d="M7 6a5 5 0 0 1 0 8M10 4a8 8 0 0 1 0 12"/>
                                                    </svg>
                                                </span>
                                                <span class="membership-card-tile-type">Card</span>
                                                <span class="membership-card-owned-badge membership-card-owned-badge--{{ strtolower($customerCard->status_label) }}">{{ $customerCard->status_label }}</span>
                                            </span>
                                            <span class="membership-card-tile-name">{{ $customerCard->plan->name }}</span>
                                            <span class="membership-card-tile-discount">{{ $customerCard->discount_label }}</span>
                                            <span class="membership-card-tile-validity">{{ $customerCard->expiry_label }}</span>
                                            <span class="membership-card-tile-wordmark">Side House</span>
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        @foreach ($customerCards as $customerCard)
                            <section class="membership-perks-view membership-card-plan-view" data-active-cards-view="details" data-membership-id="{{ $customerCard->id }}" aria-labelledby="active-card-title-{{ $customerCard->id }}" hidden>
                                <button class="membership-perks-back" type="button" data-active-card-back aria-label="Back to active discounts"><span aria-hidden="true">←</span> Back to cards</button>
                                <h3 class="membership-card-view-title" id="active-card-title-{{ $customerCard->id }}" data-active-card-heading tabindex="-1">{{ $customerCard->plan->name }}</h3>
                                <article class="membership-card-preview" aria-label="{{ $customerCard->status_label }} membership Card">
                                    <div class="membership-card-preview-heading">
                                        <span class="membership-card-chip" aria-hidden="true">
                                            <svg viewBox="0 0 24 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round">
                                                <rect x="1" y="1" width="22" height="18" rx="4"/>
                                                <path d="M7 6a5 5 0 0 1 0 8M10 4a8 8 0 0 1 0 12"/>
                                            </svg>
                                        </span>
                                        <span class="membership-card-tile-type">Card</span>
                                    </div>
                                    <h4>{{ $customerCard->plan->name }}</h4>
                                    <p class="membership-card-preview-discount">{{ $customerCard->discount_label }}</p>
                                    <p class="membership-card-tile-validity">{{ $customerCard->expiry_label }}</p>
                                    <p class="membership-card-tile-wordmark">Side House</p>
                                    <img class="membership-card-preview-qr" src="data:image/svg+xml;base64,{{ $customerCard->qr_svg_base64 }}" alt="QR code containing Card plan information only" width="220" height="220">
                                    <p class="membership-card-qr-note">Plan information only; this is not a payment code.</p>
                                </article>
                                <dl class="membership-card-facts">
                                    <div><dt>Discount</dt><dd>{{ $customerCard->discount_label }}</dd></div>
                                    <div><dt>Applies to</dt><dd>Standard court bookings</dd></div>
                                    <div><dt>Price paid</dt><dd>{{ $customerCard->paid_price_label }}</dd></div>
                                    <div><dt>Start date</dt><dd>{{ $customerCard->start_date->format('M j, Y') }}</dd></div>
                                    <div><dt>Expiry</dt><dd>{{ $customerCard->expiry_date->format('M j, Y') }}</dd></div>
                                    <div><dt>Status</dt><dd>{{ $customerCard->status_label }}</dd></div>
                                </dl>
                                <div class="membership-card-deactivate-actions membership-card-state-actions">
                                    @if ($customerCard->can_deactivate_card)
                                        <button class="membership-button membership-button-secondary membership-card-deactivate" type="button" data-active-card-deactivate aria-label="Deactivate {{ $customerCard->plan->name }}">Deactivate</button>
                                    @elseif ($customerCard->can_activate_card)
                                        <button class="membership-button membership-button-secondary membership-card-activate" type="button" data-card-activate data-activate-url="{{ route('user.membership.cards.activate', ['membership' => $customerCard->id]) }}" aria-label="Activate {{ $customerCard->plan->name }}">Activate</button>
                                    @endif
                                    <button class="membership-button membership-button-secondary membership-button-destructive" type="button" data-active-card-neglect data-membership-id="{{ $customerCard->id }}" data-card-name="{{ $customerCard->plan->name }}" data-neglect-url="{{ route('user.membership.cards.neglect', ['membership' => $customerCard->id]) }}">Neglect</button>
                                </div>
                            </section>

                            @if ($customerCard->can_deactivate_card)
                                <section class="membership-perks-view membership-card-plan-view" data-active-cards-view="confirm" data-membership-id="{{ $customerCard->id }}" aria-labelledby="active-card-confirm-title-{{ $customerCard->id }}" hidden>
                                    <button class="membership-perks-back" type="button" data-active-card-confirm-back aria-label="Back to {{ $customerCard->plan->name }} details"><span aria-hidden="true">←</span> Back to card</button>
                                    <h3 class="membership-card-view-title" id="active-card-confirm-title-{{ $customerCard->id }}" data-active-card-heading tabindex="-1">Deactivate {{ $customerCard->plan->name }}?</h3>
                                    <p class="membership-card-deactivate-confirmation">Deactivate {{ $customerCard->plan->name }}? You will stop getting {{ $customerCard->discount_label }} standard court bookings. This can't be undone and the amount you paid is not refunded.</p>
                                    <div class="membership-card-deactivate-actions">
                                        <button class="membership-button membership-button-secondary" type="button" data-active-card-confirm-back>Keep card</button>
                                        <button class="membership-button membership-card-deactivate-confirm" type="button" data-card-deactivate data-deactivate-url="{{ route('user.membership.cards.deactivate', ['membership' => $customerCard->id]) }}" aria-label="Confirm deactivation of {{ $customerCard->plan->name }}">Deactivate card</button>
                                    </div>
                                </section>
                            @endif
                        @endforeach
                    </section>
                </div>

                <div class="membership-modal-overlay membership-neglect-overlay" id="membershipNeglectModal" role="presentation" aria-hidden="true" hidden>
                    <section class="membership-modal membership-neglect-modal" role="dialog" aria-modal="true" aria-labelledby="membershipNeglectTitle" aria-describedby="membershipNeglectDescription" tabindex="-1">
                        <h2 class="membership-card-view-title" id="membershipNeglectTitle" tabindex="-1">Remove Card?</h2>
                        <p class="membership-card-deactivate-confirmation" id="membershipNeglectDescription">This Card will be permanently removed from your memberships. Its discount will stop, and no refund will be given.</p>
                        <p class="membership-perks-error" id="membershipNeglectError" role="alert" hidden></p>
                        <div class="membership-card-deactivate-actions">
                            <button class="membership-button membership-button-secondary" type="button" data-neglect-cancel>Cancel</button>
                            <button class="membership-button membership-button-secondary membership-button-destructive" type="button" data-neglect-confirm>Confirm</button>
                        </div>
                    </section>
                </div>

                <div class="membership-modal-overlay" id="membershipProfileEditModal" role="presentation" aria-hidden="true" aria-busy="false" hidden>
                    <section class="membership-modal" role="dialog" aria-modal="true" aria-labelledby="membership-edit-title" aria-describedby="membership-edit-description">
                        <header class="membership-modal-header">
                            <div>
                                <p class="membership-eyebrow">Side House community</p>
                                <h2 id="membership-edit-title">Edit membership profile</h2>
                            </div>
                            <button class="membership-modal-close" type="button" data-membership-close aria-label="Close edit membership profile">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                    <path d="m6 6 12 12M18 6 6 18"/>
                                </svg>
                            </button>
                        </header>
                        <p class="membership-modal-description" id="membership-edit-description">Update the details shown on your membership profile.</p>
                        <p class="membership-skill-note">Skill level is set by Side House staff.</p>
                        <form class="membership-form" data-membership-form data-http-method="PATCH" action="{{ $profileUpdateUrl }}" method="POST" novalidate>
                            @csrf
                            <fieldset class="membership-field membership-days-field" data-error-control="playing_days" aria-invalid="false" aria-describedby="membershipPlayingDaysError">
                                <legend>Playing days <span>Choose at least one</span></legend>
                                <div class="membership-day-options">
                                    @foreach ($playingDays as $weekday => $label)
                                        <label class="membership-day-option">
                                            <input type="checkbox" name="playing_days[]" value="{{ $weekday }}" @checked(in_array($weekday, $profileDayNumbers, true))>
                                            <span>{{ $label }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                <span class="membership-field-error" id="membershipPlayingDaysError" data-error-for="playing_days" role="alert" hidden></span>
                            </fieldset>
                            <div class="membership-field">
                                <label for="membershipContactName">Name</label>
                                <input id="membershipContactName" name="name" type="text" value="{{ $profile->contact_name }}" maxlength="255" autocomplete="name" required aria-invalid="false" aria-describedby="membershipNameError">
                                <span class="membership-field-error" id="membershipNameError" data-error-for="name" role="alert" hidden></span>
                            </div>
                            <div class="membership-field">
                                <label for="membershipContactPhone">Phone number</label>
                                <input id="membershipContactPhone" name="phone_number" type="tel" value="{{ $profile->contact_phone }}" maxlength="30" placeholder="09XX XXX XXXX" autocomplete="tel" required aria-invalid="false" aria-describedby="membershipPhoneError">
                                <span class="membership-field-error" id="membershipPhoneError" data-error-for="phone_number" role="alert" hidden></span>
                            </div>
                            <div class="membership-field">
                                <label for="membershipContactEmail">Email</label>
                                <input id="membershipContactEmail" name="email" type="email" value="{{ $profile->contact_email }}" maxlength="255" autocomplete="email" required aria-invalid="false" aria-describedby="membershipEmailError">
                                <span class="membership-field-error" id="membershipEmailError" data-error-for="email" role="alert" hidden></span>
                            </div>
                            <button class="membership-button membership-submit" type="submit" data-membership-submit>Save changes</button>
                        </form>
                    </section>
                </div>
            @endif

            <section class="open-plays" aria-labelledby="open-plays-title">
                <div class="open-plays-heading">
                    <div>
                        <p class="membership-eyebrow">Play together</p>
                        <h2 id="open-plays-title">Current open plays</h2>
                    </div>
                    <span class="open-plays-window">Next 30 days</span>
                </div>

                @if (! $canJoinOpenPlays)
                    <p class="open-plays-view-as-notice" role="status">Switch back to your own account to join open plays.</p>
                @endif

                @if (empty($openPlays))
                    <p class="open-plays-empty">No open plays right now.</p>
                @else
                    <div class="open-plays-list">
                        @foreach ($openPlays as $openPlay)
                            @php
                                $alreadyBooked = (bool) ($openPlay['already_booked'] ?? false);
                                $canJoinOpenPlay = $canJoinOpenPlays && ! $openPlay['is_full'] && ! $alreadyBooked;
                                $bookingParams = [
                                    'date' => $openPlay['date'],
                                    'time' => $openPlay['start_time'],
                                ];
                                if ($openPlay['booking_court_id'] !== null) {
                                    $bookingParams['court'] = (string) $openPlay['booking_court_id'];
                                }
                                $disabledReason = $alreadyBooked
                                    ? "You've already booked this open play session."
                                    : ($openPlay['is_full']
                                        ? 'This open play is full.'
                                        : 'Switch back to your own account to join.');
                            @endphp
                            @if ($canJoinOpenPlay)
                                <a class="open-play-item open-play-item-link" href="{{ route('book.index', $bookingParams) }}" aria-label="Join {{ $openPlay['title'] }} on {{ $openPlay['date_label'] }} at {{ $openPlay['time_label'] }}, {{ $openPlay['court_label'] }}">
                            @else
                                <article class="open-play-item open-play-item--disabled" aria-disabled="true" aria-label="{{ $openPlay['title'] }}, {{ $openPlay['date_label'] }}, {{ $openPlay['time_label'] }}, {{ $openPlay['court_label'] }}. {{ $disabledReason }}">
                            @endif
                                <div class="open-play-date">
                                    <span class="open-play-date-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                            <rect x="3" y="5" width="18" height="16" rx="2"/>
                                            <path d="M16 3v4M8 3v4M3 10h18"/>
                                        </svg>
                                    </span>
                                    <div>
                                        <h3>{{ $openPlay['title'] }}</h3>
                                        <p>{{ $openPlay['date_label'] }} · {{ $openPlay['time_label'] }}</p>
                                    </div>
                                    @if ($canJoinOpenPlay)
                                        <span class="open-play-link-arrow" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="m9 18 6-6-6-6"/>
                                            </svg>
                                        </span>
                                    @endif
                                </div>
                                <dl class="open-play-details">
                                    <div>
                                        <dt>Court</dt>
                                        <dd>{{ $openPlay['court_label'] }}</dd>
                                    </div>
                                    <div>
                                        <dt>Price per player</dt>
                                        <dd>
                                            @if ($openPlay['price_per_player'] == 0)
                                                Free
                                            @else
                                                ₱{{ number_format($openPlay['price_per_player'], 2) }}
                                            @endif
                                        </dd>
                                    </div>
                                    <div class="open-play-capacity">
                                        <dt>Availability</dt>
                                        <dd>
                                            <span>{{ $openPlay['spots_left'] }} of {{ $openPlay['max_players'] }} left</span>
                                            @if ($alreadyBooked)
                                                <span class="open-play-booked" title="You've already booked this open play session.">You've already booked this open play session.</span>
                                            @elseif ($openPlay['is_full'])
                                                <span class="open-play-full">Full</span>
                                            @endif
                                        </dd>
                                    </div>
                                </dl>
                            @if ($canJoinOpenPlay)
                                </a>
                            @else
                                </article>
                            @endif
                        @endforeach
                    </div>
                @endif
            </section>
        @else
            <section class="membership-empty-state" aria-labelledby="membership-empty-title">
                <span class="membership-empty-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="9" cy="8" r="4"/>
                        <path d="M2.5 21v-1a6.5 6.5 0 0 1 13 0v1M19 8v6M16 11h6"/>
                    </svg>
                </span>
                <h2 id="membership-empty-title">Not a member yet</h2>
                @if ($activeCards->isNotEmpty())
                    <p>Your gifted card is active. Complete your member profile to see other members and competitions.</p>
                    <button class="membership-button" type="button" data-membership-open>Complete member profile</button>
                @else
                    <p>Join Side House to see other members and competitions.</p>
                    <button class="membership-button" type="button" data-membership-open>Be a member</button>
                @endif
            </section>

            <div class="membership-modal-overlay" id="membershipJoinModal" role="presentation" aria-hidden="true" aria-busy="false" hidden>
                <section class="membership-modal" role="dialog" aria-modal="true" aria-labelledby="membership-modal-title" aria-describedby="membership-modal-description">
                    <header class="membership-modal-header">
                        <div>
                            <p class="membership-eyebrow">Side House community</p>
                            <h2 id="membership-modal-title">Become a member</h2>
                        </div>
                        <button class="membership-modal-close" type="button" data-membership-close aria-label="Close membership form">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                <path d="m6 6 12 12M18 6 6 18"/>
                            </svg>
                        </button>
                    </header>
                    <p class="membership-modal-description" id="membership-modal-description">Tell us a little about how you like to play.</p>

                    <form class="membership-form" data-membership-form action="{{ route('user.membership.store') }}" method="POST" novalidate>
                        @csrf
                        <fieldset class="membership-field membership-days-field" data-error-control="playing_days" aria-invalid="false" aria-describedby="membershipPlayingDaysError">
                            <legend>Playing days <span>Choose at least one</span></legend>
                            <div class="membership-day-options">
                                @foreach ($playingDays as $weekday => $label)
                                    <label class="membership-day-option">
                                        <input type="checkbox" name="playing_days[]" value="{{ $weekday }}">
                                        <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <span class="membership-field-error" id="membershipPlayingDaysError" data-error-for="playing_days" role="alert" hidden></span>
                        </fieldset>

                        <div class="membership-field">
                            <label for="membershipContactName">Name</label>
                            <input id="membershipContactName" name="name" type="text" value="{{ auth()->user()->name }}" maxlength="255" autocomplete="name" required aria-invalid="false" aria-describedby="membershipNameError">
                            <span class="membership-field-error" id="membershipNameError" data-error-for="name" role="alert" hidden></span>
                        </div>

                        <div class="membership-field">
                            <label for="membershipContactPhone">Phone number</label>
                            <input id="membershipContactPhone" name="phone_number" type="tel" value="{{ auth()->user()->phone_number ?? '' }}" maxlength="30" placeholder="09XX XXX XXXX" autocomplete="tel" required aria-invalid="false" aria-describedby="membershipPhoneError">
                            <span class="membership-field-error" id="membershipPhoneError" data-error-for="phone_number" role="alert" hidden></span>
                        </div>

                        <div class="membership-field">
                            <label for="membershipContactEmail">Email</label>
                            <input id="membershipContactEmail" name="email" type="email" value="{{ auth()->user()->email }}" maxlength="255" autocomplete="email" required aria-invalid="false" aria-describedby="membershipEmailError">
                            <span class="membership-field-error" id="membershipEmailError" data-error-for="email" role="alert" hidden></span>
                        </div>

                        <button class="membership-button membership-submit" type="submit" data-membership-submit>Join Side House</button>
                    </form>
                </section>
            </div>
        @endif
    </div>

    <div class="toast-container membership-toast-container" id="membershipToastContainer" aria-live="polite" aria-atomic="false"></div>
    <div id="membershipFlash" data-success="{{ session('success', '') }}" hidden></div>
@endsection

@push('scripts')
    <script src="{{ asset('js/user/membership.js') }}?v={{ filemtime(public_path('js/user/membership.js')) }}" defer></script>
@endpush
