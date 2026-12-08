<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BusinessSetting;
use App\Services\UserAccessService;
use App\Support\ActivityLogger;
use App\Support\MfaChallengeSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ConfigurationController extends Controller
{
    /** Shows the current operating-hours and peak-pricing settings. */
    public function index(
        Request $request,
        UserAccessService $access,
        MfaChallengeSettings $mfaChallengeSettings,
    ): View
    {
        $settings = BusinessSetting::current();
        $viewData = ['settings' => $settings];
        if (
            $request->user()?->role === 'admin'
            && $access->effectiveRole($request->user(), $request) === 'admin'
        ) {
            $viewData['mfaChallengeSettings'] = $mfaChallengeSettings->current();
        }

        return view('admin.configuration.index', $viewData);
    }

    /**
     * Updates the single business_settings row. BusinessSetting::saved()
     * already clears the cache, so this takes effect on the very next
     * guest/user booking request.
     *
     * closed_weekdays comes in as a checkbox array (present only for
     * checked days, absent entirely if none are checked), so it's
     * normalized to [] rather than left null before saving.
     */
    public function updateHours(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'open_hour' => ['required', 'integer', 'between:0,23'],
            'close_hour' => ['required', 'integer', 'between:0,23'],
            'step_minutes' => ['required', 'integer', 'in:15,30,60'],
            'min_duration_hours' => ['required', 'integer', 'min:1', 'max:24'],
            'max_duration_hours' => ['required', 'integer', 'min:1', 'max:24', 'gte:min_duration_hours'],
            'closed_weekdays' => ['nullable', 'array'],
            'closed_weekdays.*' => ['integer', 'between:0,6'],
        ]);

        $validated['closed_weekdays'] = array_values(array_unique(array_map(
            'intval',
            $validated['closed_weekdays'] ?? []
        )));

        $settings = BusinessSetting::current();
        $settings->update($validated);

        ActivityLogger::log(
            'schedule.hours_updated',
            auth()->user()->name . ' updated the booking hours configuration.',
            subject: $settings,
            properties: $validated,
        );

        return redirect()
            ->route('admin.configuration.index')
            ->with('success', 'Operating hours updated.');
    }

    /**
     * Updates the peak-pricing fields on the single business_settings
     * row. Same cache-busting story as updateHours() — BusinessSetting::saved()
     * clears the cache, so this applies to the very next booking request.
     *
     * peak_start_hour === peak_end_hour is allowed on purpose: that's how
     * the admin turns peak pricing off (see BusinessSetting::hasPeakPricing()),
     * so it isn't rejected here.
     */
    public function updatePricing(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'peak_start_hour' => ['required', 'integer', 'between:0,23'],
            'peak_end_hour' => ['required', 'integer', 'between:0,23'],
            'peak_adjustment_type' => ['required', 'in:flat,percent'],
            'peak_adjustment_value' => ['required', 'numeric', 'min:0', 'max:1000'],
        ]);

        $settings = BusinessSetting::current();
        $settings->update($validated);

        ActivityLogger::log(
            'schedule.pricing_updated',
            auth()->user()->name . ' updated the peak pricing configuration.',
            subject: $settings,
            properties: $validated,
        );

        return redirect()
            ->route('admin.configuration.index')
            ->with('success', 'Peak pricing updated.');
    }

    public function updateMfaChallenge(
        Request $request,
        UserAccessService $access,
        MfaChallengeSettings $mfaChallengeSettings,
    ): RedirectResponse {
        $actor = $request->user();
        abort_unless(
            $actor?->role === 'admin' && $access->effectiveRole($actor, $request) === 'admin',
            403,
        );

        $validated = $request->validate([
            'max_wrong_codes' => ['required', 'integer', 'between:3,10'],
            'lockout_minutes' => ['required', 'integer', 'between:1,60'],
            'timeout_minutes' => ['required', 'integer', 'between:2,15'],
        ]);
        $newValues = array_map('intval', $validated);
        $oldValues = $mfaChallengeSettings->current();
        $changedOldValues = [];
        $changedNewValues = [];

        foreach ($newValues as $key => $value) {
            if ($oldValues[$key] !== $value) {
                $changedOldValues[$key] = $oldValues[$key];
                $changedNewValues[$key] = $value;
            }
        }

        if ($changedNewValues !== []) {
            $mfaChallengeSettings->save($changedNewValues, (int) $actor->user_id);

            ActivityLogger::log(
                'configuration.mfa_challenge_updated',
                $actor->name.' updated the MFA challenge settings.',
                actor: $actor,
                properties: [
                    'old_values' => $changedOldValues,
                    'new_values' => $changedNewValues,
                ],
            );
        }

        return redirect()
            ->route('admin.configuration.index')
            ->with('success', 'MFA challenge settings updated.');
    }

    public function updateChristmasTheme(Request $request, UserAccessService $access): RedirectResponse
    {
        $role = $access->effectiveRole($request->user(), $request);
        abort_unless(in_array($role, ['admin', 'owner'], true), 403);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $settings = BusinessSetting::current();
        $enabled = (bool) $validated['enabled'];

        if ((bool) $settings->christmas_theme_enabled !== $enabled) {
            $settings->update(['christmas_theme_enabled' => $enabled]);

            ActivityLogger::log(
                'configuration.christmas_theme_updated',
                auth()->user()->name . ' turned the Christmas theme ' . ($enabled ? 'on.' : 'off.'),
                subject: $settings,
                properties: ['enabled' => $enabled],
            );
        }

        $configurationRoute = $role === 'owner'
            ? 'owner.configuration'
            : 'admin.configuration.index';

        return redirect()
            ->route($configurationRoute)
            ->with('success', 'Christmas theme turned ' . ($enabled ? 'on.' : 'off.'));
    }
}
