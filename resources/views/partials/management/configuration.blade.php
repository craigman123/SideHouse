<div class="schedule-page admin-configuration-page">

        <div class="schedule-header">
            <div>
                <h1 class="schedule-title">Configuration</h1>
                <p class="schedule-subtitle">Manage your site settings and preferences.</p>
            </div>
        </div>

        {{-- Top-right toast notifications --}}
        @if (session('success') || session('error') || $errors->any())
            <div id="scheduleToastWrap" class="schedule-toast-wrap">
                @if (session('success'))
                    <div class="schedule-toast schedule-toast-success" role="alert">
                        <span>{{ session('success') }}</span>
                        <button type="button" class="schedule-toast-close btn-ghost-danger" aria-label="Dismiss">&times;</button>
                    </div>
                @endif
                @if (session('error'))
                    <div class="schedule-toast schedule-toast-error" role="alert">
                        <span>{{ session('error') }}</span>
                        <button type="button" class="schedule-toast-close btn-ghost-danger" aria-label="Dismiss">&times;</button>
                    </div>
                @endif
                @if ($errors->any())
                    {{-- Validation failures still get their own inline @error() text
                         next to the offending field, but they also get a toast so a
                         failed submit is never silent / easy to miss. --}}
                    <div class="schedule-toast schedule-toast-error" role="alert">
                        <span>{{ $errors->first() }}</span>
                        <button type="button" class="schedule-toast-close btn-ghost-danger" aria-label="Dismiss">&times;</button>
                    </div>
                @endif
            </div>
        @endif



        {{-- ---------- Operating hours ---------- --}}
        <div class="schedule-panel">
            <div class="schedule-panel-header">
                <h2>Operating Hours</h2>
                <p class="schedule-panel-note">Applies to every court. Set Close before Open (e.g. Open 8 AM, Close 7 AM) for a window that crosses midnight.</p>
            </div>

            <form method="POST" action="{{ route('admin.configuration.hours.update') }}" class="schedule-hours-form">
                @csrf
                @method('PUT')

                <div class="schedule-field-grid">
                    <div class="schedule-field">
                        <label for="open_hour">Opens At</label>
                        <select name="open_hour" id="open_hour">
                            @for ($h = 0; $h < 24; $h++)
                                <option value="{{ $h }}" @selected($settings->open_hour === $h)>
                                    {{ \Carbon\Carbon::createFromTime($h, 0)->format('g:i A') }}
                                </option>
                            @endfor
                        </select>
                        @error('open_hour') <span class="schedule-field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="schedule-field">
                        <label for="close_hour">Closes At</label>
                        <select name="close_hour" id="close_hour">
                            @for ($h = 0; $h < 24; $h++)
                                <option value="{{ $h }}" @selected($settings->close_hour === $h)>
                                    {{ \Carbon\Carbon::createFromTime($h, 0)->format('g:i A') }}
                                </option>
                            @endfor
                        </select>
                        @error('close_hour') <span class="schedule-field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="schedule-field">
                        <label for="step_minutes">Slot Length</label>
                        <select name="step_minutes" id="step_minutes">
                            <option value="15" @selected($settings->step_minutes === 15)>15 minutes</option>
                            <option value="30" @selected($settings->step_minutes === 30)>30 minutes</option>
                            <option value="60" @selected($settings->step_minutes === 60)>60 minutes</option>
                        </select>
                        @error('step_minutes') <span class="schedule-field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="schedule-field">
                        <label for="min_duration_hours">Min Booking (hrs)</label>
                        <input type="number" name="min_duration_hours" id="min_duration_hours" min="1" max="24" value="{{ old('min_duration_hours', $settings->min_duration_hours) }}">
                        @error('min_duration_hours') <span class="schedule-field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="schedule-field">
                        <label for="max_duration_hours">Max Booking (hrs)</label>
                        <input type="number" name="max_duration_hours" id="max_duration_hours" min="1" max="24" value="{{ old('max_duration_hours', $settings->max_duration_hours) }}">
                        @error('max_duration_hours') <span class="schedule-field-error">{{ $message }}</span> @enderror
                    </div>
                </div>

                {{-- ---------- Weekly closures ---------- --}}
                <div class="schedule-field schedule-field-weekdays">
                    <label>Closed Every Week On</label>
                    <p class="schedule-panel-note schedule-weekdays-note">Applies to every court, every week.</p>

                    @php
                        $weekdayLabels = [0 => 'Sun', 1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat'];
                        $checkedWeekdays = old('closed_weekdays', $settings->closed_weekdays);
                    @endphp

                    <div class="schedule-weekday-group">
                        @foreach ($weekdayLabels as $value => $label)
                            <label class="schedule-weekday-option">
                                <input
                                    type="checkbox"
                                    name="closed_weekdays[]"
                                    value="{{ $value }}"
                                    @checked(in_array($value, $checkedWeekdays))
                                >
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('closed_weekdays') <span class="schedule-field-error">{{ $message }}</span> @enderror
                </div>

                <div class="schedule-form-actions">
                    <button type="submit" class="btn btn-primary">Save Hours</button>
                </div>
            </form>
        </div>

        {{-- ---------- Peak / night pricing ---------- --}}
        <div class="schedule-panel">
            <div class="schedule-panel-header">
                <h2>Peak Pricing</h2>
                <p class="schedule-panel-note">Applies to every court. Adds a surcharge to bookings that fall inside this window — e.g. the higher electricity cost of running the night lights. Leave both times the same to turn peak pricing off. Set Ends before Starts (e.g. Starts 5 PM, Ends 6 AM) for a window that crosses midnight.</p>
            </div>

            <form method="POST" action="{{ route('admin.configuration.pricing.update') }}" class="schedule-hours-form">
                @csrf
                @method('PUT')

                <div class="schedule-field-grid">
                    <div class="schedule-field">
                        <label for="peak_start_hour">Starts At</label>
                        <select name="peak_start_hour" id="peak_start_hour">
                            @for ($h = 0; $h < 24; $h++)
                                <option value="{{ $h }}" @selected(old('peak_start_hour', $settings->peak_start_hour) === $h)>
                                    {{ \Carbon\Carbon::createFromTime($h, 0)->format('g:i A') }}
                                </option>
                            @endfor
                        </select>
                        @error('peak_start_hour') <span class="schedule-field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="schedule-field">
                        <label for="peak_end_hour">Ends At</label>
                        <select name="peak_end_hour" id="peak_end_hour">
                            @for ($h = 0; $h < 24; $h++)
                                <option value="{{ $h }}" @selected(old('peak_end_hour', $settings->peak_end_hour) === $h)>
                                    {{ \Carbon\Carbon::createFromTime($h, 0)->format('g:i A') }}
                                </option>
                            @endfor
                        </select>
                        @error('peak_end_hour') <span class="schedule-field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="schedule-field">
                        <label for="peak_adjustment_type">Surcharge Type</label>
                        <select name="peak_adjustment_type" id="peak_adjustment_type">
                            <option value="flat" @selected(old('peak_adjustment_type', $settings->peak_adjustment_type) === 'flat')>Flat amount (₱ per hour)</option>
                            <option value="percent" @selected(old('peak_adjustment_type', $settings->peak_adjustment_type) === 'percent')>Percent of hourly rate</option>
                        </select>
                        @error('peak_adjustment_type') <span class="schedule-field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="schedule-field">
                        <label for="peak_adjustment_value">Surcharge Amount</label>
                        <input type="number" name="peak_adjustment_value" id="peak_adjustment_value" min="0" max="1000" step="0.01" value="{{ old('peak_adjustment_value', $settings->peak_adjustment_value) }}">
                        @error('peak_adjustment_value') <span class="schedule-field-error">{{ $message }}</span> @enderror
                    </div>
                </div>

                <div class="schedule-form-actions">
                    <button type="submit" class="btn btn-primary">Save Peak Pricing</button>
                </div>
            </form>
        </div>

        @isset($mfaChallengeSettings)
            @unless ($ownerView ?? false)
                <div class="schedule-panel mfa-challenge-settings">
                    <div class="schedule-panel-header">
                        <h2>MFA challenge</h2>
                        <p class="schedule-panel-note">Tune challenge lockout and expiry. MFA remains required for the same accounts and roles.</p>
                    </div>

                    <form method="POST" action="{{ role_route('admin.configuration.mfa-challenge.update') }}" class="schedule-hours-form">
                        @csrf
                        @method('PUT')

                        <div class="schedule-field-grid">
                            <div class="schedule-field">
                                <label for="mfa_max_wrong_codes">Max wrong codes</label>
                                <input
                                    type="number"
                                    name="max_wrong_codes"
                                    id="mfa_max_wrong_codes"
                                    min="3"
                                    max="10"
                                    value="{{ old('max_wrong_codes', $mfaChallengeSettings['max_wrong_codes']) }}"
                                    required
                                >
                                <p class="schedule-panel-note">Default: 5. Allowed: 3 to 10.</p>
                                @error('max_wrong_codes') <span class="schedule-field-error">{{ $message }}</span> @enderror
                            </div>

                            <div class="schedule-field">
                                <label for="mfa_lockout_minutes">Lockout (minutes)</label>
                                <input
                                    type="number"
                                    name="lockout_minutes"
                                    id="mfa_lockout_minutes"
                                    min="1"
                                    max="60"
                                    value="{{ old('lockout_minutes', $mfaChallengeSettings['lockout_minutes']) }}"
                                    required
                                >
                                <p class="schedule-panel-note">Default: 1. Allowed: 1 to 60.</p>
                                @error('lockout_minutes') <span class="schedule-field-error">{{ $message }}</span> @enderror
                            </div>

                            <div class="schedule-field">
                                <label for="mfa_timeout_minutes">MFA step duration (minutes)</label>
                                <input
                                    type="number"
                                    name="timeout_minutes"
                                    id="mfa_timeout_minutes"
                                    min="2"
                                    max="15"
                                    value="{{ old('timeout_minutes', $mfaChallengeSettings['timeout_minutes']) }}"
                                    required
                                >
                                <p class="schedule-panel-note">Default: 5. Allowed: 2 to 15.</p>
                                @error('timeout_minutes') <span class="schedule-field-error">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        <div class="schedule-form-actions">
                            <button type="submit" class="btn btn-primary">Save MFA settings</button>
                        </div>
                    </form>
                </div>
            @endunless
        @endisset

        <div class="schedule-panel christmas-theme-settings">
            <div class="schedule-panel-header">
                <h2>Christmas theme</h2>
                <p class="schedule-panel-note">Decorations on the landing, login, and register pages.</p>
            </div>

            <form method="POST" action="{{ route('configuration.christmas-theme.update') }}">
                @csrf
                @method('PUT')
                <div class="christmas-theme-control">
                    <span class="christmas-theme-status" aria-live="polite">
                        Christmas theme is {{ $settings->christmas_theme_enabled ? 'On' : 'Off' }}
                    </span>
                    <button
                        type="submit"
                        name="enabled"
                        value="{{ $settings->christmas_theme_enabled ? '0' : '1' }}"
                        class="christmas-theme-switch{{ $settings->christmas_theme_enabled ? ' is-on' : '' }}"
                        role="switch"
                        aria-checked="{{ $settings->christmas_theme_enabled ? 'true' : 'false' }}"
                        aria-label="Christmas theme is {{ $settings->christmas_theme_enabled ? 'on; activate to turn off' : 'off; activate to turn on' }}"
                    >
                        <span class="christmas-theme-switch-thumb" aria-hidden="true"></span>
                    </button>
                </div>
            </form>
        </div>

    </div>
