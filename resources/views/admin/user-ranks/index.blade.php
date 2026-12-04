@extends($layout)

@section('title', 'User Ranks | Side House')
@section('page-title', 'User Ranks')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/admin/user-ranks.css') . '?v=' . filemtime(public_path('css/admin/user-ranks.css')) }}">
@endpush

@section('content')
    <div
        class="user-ranks-page"
        data-user-ranks
        data-leaderboard-url="{{ $leaderboardUrl }}"
        data-open-play-cards-url="{{ $openPlayCardsUrl }}"
        data-standings-url-template="{{ $standingsUrlTemplate }}"
        data-player-url-template="{{ $playerUrlTemplate }}"
        data-change-level-url-template="{{ $changeLevelUrlTemplate }}"
        data-effective-role="{{ $effectiveRole }}"
        data-write-disabled="{{ $writeDisabled ? 'true' : 'false' }}"
    >
        <div class="user-ranks-intro">
            <p>All-time tokens and results from finalized open plays.</p>
            @if ($writeDisabled)
                <p class="user-ranks-message" role="status">Admin view-as is read-only. Switch back to your admin view to change skill levels.</p>
            @endif
        </div>

        <div class="user-ranks-tabs" role="tablist" aria-label="User rank views">
            <button type="button" class="user-ranks-tab is-active" role="tab" aria-selected="true" data-ranks-tab="leaderboard">
                Leaderboard
            </button>
            <button type="button" class="user-ranks-tab" role="tab" aria-selected="false" data-ranks-tab="standings">
                Open play standings
            </button>
        </div>

        <section class="user-ranks-panel" role="tabpanel" data-ranks-panel="leaderboard">
            <div class="user-ranks-panel-heading">
                <div>
                    <h2>Leaderboard</h2>
                    <p>Members ranked by finalized tokens, then wins.</p>
                </div>
            </div>

            <form class="user-ranks-filters" data-leaderboard-form>
                <label class="user-ranks-field">
                    <span>Search members</span>
                    <input type="search" name="q" maxlength="100" autocomplete="off" placeholder="Name or email">
                </label>
                <label class="user-ranks-field">
                    <span>Skill level</span>
                    <select name="level">
                        <option value="">All levels</option>
                        @foreach ($levels as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="user-ranks-button user-ranks-button--primary">Search</button>
            </form>

            <p class="user-ranks-message" role="status" aria-live="polite" data-leaderboard-message></p>
            <div class="user-ranks-table-wrap" tabindex="0" aria-label="Leaderboard table">
                <table class="user-ranks-table data-table">
                    <thead>
                        <tr>
                            <th scope="col">Position</th>
                            <th scope="col">Name</th>
                            <th scope="col">Level</th>
                            <th scope="col" class="col-num">Open plays</th>
                            <th scope="col" class="col-num">Wins</th>
                            <th scope="col" class="col-num">Losses</th>
                            <th scope="col" class="col-num">Podiums</th>
                            <th scope="col" class="col-num">Total tokens</th>
                        </tr>
                    </thead>
                    <tbody data-leaderboard-rows></tbody>
                </table>
            </div>
            <div class="user-ranks-pagination" data-leaderboard-pagination hidden>
                <button type="button" class="user-ranks-button user-ranks-button--secondary" data-leaderboard-previous>Previous</button>
                <span data-leaderboard-page></span>
                <button type="button" class="user-ranks-button user-ranks-button--secondary" data-leaderboard-next>Next</button>
            </div>
        </section>

        <section class="user-ranks-panel" role="tabpanel" data-ranks-panel="standings" hidden>
            <div class="user-ranks-panel-heading">
                <div>
                    <h2>Open play standings</h2>
                    <p>Browse open plays and view standings for finalized events.</p>
                </div>
            </div>

            <div class="user-ranks-open-play-browser" data-open-play-browser role="region" aria-label="Open play cards" aria-busy="false">
                <div class="user-ranks-open-play-filter">
                    <label class="user-ranks-field">
                        <span>Filter by date</span>
                        <input type="date" name="date" data-open-play-date>
                    </label>
                    <button type="button" class="user-ranks-button user-ranks-button--secondary" data-open-play-date-clear>Clear date</button>
                </div>
                <p class="user-ranks-message" role="status" aria-live="polite" data-open-play-list-message></p>
                <div class="user-ranks-open-play-cards" data-open-play-cards aria-label="Open plays"></div>
                <div class="user-ranks-open-play-load-more" data-open-play-load-more-wrap hidden>
                    <button type="button" class="user-ranks-button user-ranks-button--secondary" data-open-play-load-more>Load more</button>
                </div>
            </div>
            <p class="user-ranks-message" role="status" aria-live="polite" data-standings-message>
                Select a finalized open play to view its standings.
            </p>
            <div class="user-ranks-event-summary" data-open-play-summary hidden></div>
            <div class="user-ranks-table-wrap" tabindex="0" aria-label="Open play standings table">
                <table class="user-ranks-table data-table">
                    <thead>
                        <tr>
                            <th scope="col">Placement</th>
                            <th scope="col">Player</th>
                            <th scope="col">Type</th>
                            <th scope="col" class="col-num">Wins</th>
                            <th scope="col" class="col-num">Losses</th>
                            <th scope="col" class="col-num">Tokens</th>
                            <th scope="col">Adjustments</th>
                        </tr>
                    </thead>
                    <tbody data-standings-rows></tbody>
                </table>
            </div>
        </section>

        <section class="user-ranks-player-detail" data-player-detail hidden aria-live="polite">
            <div class="user-ranks-panel-heading">
                <div>
                    <h2 data-player-title>Player history</h2>
                    <p data-player-level></p>
                </div>
                <button type="button" class="user-ranks-button user-ranks-button--secondary" data-player-close>Close</button>
            </div>
            <form class="user-ranks-level-change" data-change-level-form hidden>
                <h3>Change level</h3>
                <div class="user-ranks-level-change-fields">
                    <label class="user-ranks-field">
                        <span>New skill level</span>
                        <select name="skill_level" required>
                            @foreach ($levels as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="user-ranks-field">
                        <span>Reason</span>
                        <textarea name="reason" rows="2" maxlength="500" required></textarea>
                    </label>
                </div>
                <p class="user-ranks-message" role="status" aria-live="polite" data-change-level-message></p>
                <button type="submit" class="user-ranks-button user-ranks-button--primary">Save level</button>
            </form>
            <div class="user-ranks-history-grid">
                <section>
                    <h3>Level history</h3>
                    <div class="user-ranks-table-wrap" tabindex="0" aria-label="Player level history">
                        <table class="user-ranks-table data-table">
                            <thead><tr><th scope="col">Date</th><th scope="col">Change</th><th scope="col">Reason</th></tr></thead>
                            <tbody data-player-level-rows></tbody>
                        </table>
                    </div>
                    <div class="user-ranks-pagination" data-player-history-pagination hidden>
                        <button type="button" class="user-ranks-button user-ranks-button--secondary" data-player-history-previous>Previous</button>
                        <span data-player-history-page></span>
                        <button type="button" class="user-ranks-button user-ranks-button--secondary" data-player-history-next>Next</button>
                    </div>
                </section>
                <section>
                    <h3>Open plays and adjustments</h3>
                    <div class="user-ranks-table-wrap" tabindex="0" aria-label="Player open play history">
                        <table class="user-ranks-table data-table">
                            <thead><tr><th scope="col">Open play</th><th scope="col">Placement</th><th scope="col" class="col-num">W-L</th><th scope="col" class="col-num">Tokens</th><th scope="col">Adjustments</th></tr></thead>
                            <tbody data-player-open-play-rows></tbody>
                        </table>
                    </div>
                    <div class="user-ranks-pagination" data-player-open-plays-pagination hidden>
                        <button type="button" class="user-ranks-button user-ranks-button--secondary" data-player-open-plays-previous>Previous</button>
                        <span data-player-open-plays-page></span>
                        <button type="button" class="user-ranks-button user-ranks-button--secondary" data-player-open-plays-next>Next</button>
                    </div>
                </section>
            </div>
        </section>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin/user-ranks.js') . '?v=' . filemtime(public_path('js/admin/user-ranks.js')) }}" defer></script>
@endpush
