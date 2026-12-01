@extends('layouts.user')

@section('title', 'Membership | Side House')
@section('page-title', 'Memberships')
@section('page-class', 'user-membership-page')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/user/membership.css') }}?v={{ filemtime(public_path('css/user/membership.css')) }}">
@endpush

@section('content')
    <div class="membership-page">
        @if ($profile)
            <div class="membership-perks-row">
                <p class="membership-eyebrow">Your membership</p>
                <button class="membership-button membership-perks-button" type="button" data-membership-perks-open aria-haspopup="dialog" aria-controls="membershipPerksModal">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m12 3 2.2 5.3L20 10l-5.8 1.7L12 17l-2.2-5.3L4 10l5.8-1.7L12 3Z"/>
                        <path d="m19 16 .9 2.1L22 19l-2.1.9L19 22l-.9-2.1L16 19l2.1-.9L19 16Z"/>
                    </svg>
                    Members perks
                </button>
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
                        <h2 id="membership-summary-title">Member</h2>
                    </div>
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

            <div class="membership-modal-overlay" id="membershipPerksModal" role="presentation" aria-hidden="true" hidden>
                <section class="membership-modal membership-perks-modal" role="dialog" aria-modal="true" aria-labelledby="membership-perks-title" aria-describedby="membership-perks-description">
                    <header class="membership-modal-header">
                        <div>
                            <p class="membership-eyebrow">Side House community</p>
                            <h2 id="membership-perks-title">Buy perks</h2>
                        </div>
                        <button class="membership-modal-close" type="button" data-membership-perks-close aria-label="Close members perks">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                <path d="m6 6 12 12M18 6 6 18"/>
                            </svg>
                        </button>
                    </header>
                    <p class="membership-modal-description" id="membership-perks-description">Discounts available with active Card plans.</p>

                    @if ($cardPerks->isEmpty())
                        <p class="membership-perks-empty">No card perks available right now.</p>
                    @else
                        <div class="membership-perks-list">
                            @foreach ($cardPerks as $cardPerk)
                                <article class="membership-perk">
                                    <div class="membership-perk-heading">
                                        <h3>{{ $cardPerk->name }}</h3>
                                        <span class="membership-perk-discount">{{ $cardPerk->discount_label }}</span>
                                    </div>
                                    <p class="membership-perk-validity">
                                        @if ($cardPerk->expiry_date)
                                            <span>Valid through</span>
                                            <time datetime="{{ $cardPerk->expiry_date->toDateString() }}">{{ $cardPerk->expiry_date->format('M j, Y') }}</time>
                                        @else
                                            <span>No expiry</span>
                                        @endif
                                    </p>
                                </article>
                            @endforeach
                        </div>
                    @endif
                </section>
            </div>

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
                                $canJoinOpenPlay = $canJoinOpenPlays && ! $openPlay['is_full'];
                                $bookingParams = [
                                    'date' => $openPlay['date'],
                                    'time' => $openPlay['start_time'],
                                ];
                                if ($openPlay['booking_court_id'] !== null) {
                                    $bookingParams['court'] = (string) $openPlay['booking_court_id'];
                                }
                            @endphp
                            @if ($canJoinOpenPlay)
                                <a class="open-play-item open-play-item-link" href="{{ route('book.index', $bookingParams) }}" aria-label="Join {{ $openPlay['title'] }} on {{ $openPlay['date_label'] }} at {{ $openPlay['time_label'] }}, {{ $openPlay['court_label'] }}">
                            @else
                                <article class="open-play-item open-play-item--disabled" aria-disabled="true" aria-label="{{ $openPlay['title'] }}, {{ $openPlay['date_label'] }}, {{ $openPlay['time_label'] }}, {{ $openPlay['court_label'] }}. {{ $openPlay['is_full'] ? 'This open play is full.' : 'Switch back to your own account to join.' }}">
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
                                            @if ($openPlay['is_full'])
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
                <p>Join Side House to see other members and competitions.</p>
                <button class="membership-button" type="button" data-membership-open>Be a member</button>
            </section>

            <div class="membership-modal-overlay" id="membershipJoinModal" role="presentation" aria-hidden="true" hidden>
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
                        <div class="membership-field">
                            <label for="membershipSkillLevel">Skill level</label>
                            <select id="membershipSkillLevel" name="skill_level" required aria-invalid="false" aria-describedby="membershipSkillLevelError">
                                <option value="">Choose your level</option>
                                @foreach ($skillLevels as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <span class="membership-field-error" id="membershipSkillLevelError" data-error-for="skill_level" role="alert" hidden></span>
                        </div>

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
