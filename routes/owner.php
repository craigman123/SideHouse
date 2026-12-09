<?php

use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Admin\MembershipPlanController;
use App\Http\Controllers\Admin\MembershipCardGiveawayController;
use App\Http\Controllers\Admin\PrivilegedMfaController;
use App\Http\Controllers\Owner\OwnerPageController;
use App\Http\Controllers\ProfilePasswordController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'owner.only', 'admin.mfa', 'throttle.admin-management:120,1'])
    ->prefix('owner')
    ->name('owner.')
    ->controller(OwnerPageController::class)
    ->group(function () {
        Route::get('/dashboard', 'dashboard')->name('dashboard');
        Route::get('/overview/data', 'overviewData')
            ->middleware(['can.access:bookings.view', 'throttle:60,1,owner-overview-data'])
            ->name('overview.data');
        Route::get('/bookings', 'bookings')->name('bookings');
        Route::get('/courts', 'courts')->name('courts');
        Route::get('/configuration', 'configuration')->name('configuration');
        Route::get('/memberships', [MembershipPlanController::class, 'ownerIndex'])->name('memberships.index');
        Route::post('/memberships/summary', [MembershipPlanController::class, 'ownerSummary'])
            ->middleware('throttle:5,1,membership-plan-summary')
            ->name('memberships.summary');
        Route::post('/memberships/giveaway/customer-suggestions', [MembershipCardGiveawayController::class, 'suggestions'])
            ->middleware('throttle:30,1,membership-card-giveaway-suggestions')
            ->name('memberships.giveaway.suggestions');
        Route::get('/memberships/giveaway/list', [MembershipCardGiveawayController::class, 'leaderboard'])
            ->middleware('throttle:10,1,membership-card-giveaway-list')
            ->name('memberships.giveaway.list');
        Route::post('/memberships/giveaway/multi/preview', [MembershipCardGiveawayController::class, 'multiPreview'])
            ->middleware('throttle:5,1,membership-card-giveaway-multi')
            ->name('memberships.giveaway.multi.preview');
        Route::post('/memberships/giveaway/multi', [MembershipCardGiveawayController::class, 'multiGive'])
            ->middleware('throttle:5,1,membership-card-giveaway-multi')
            ->name('memberships.giveaway.multi');
        Route::post('/memberships/{membershipPlan}/giveaway/preview', [MembershipCardGiveawayController::class, 'preview'])
            ->middleware('throttle:5,1,membership-card-giveaway')
            ->name('memberships.giveaway.preview');
        Route::post('/memberships/{membershipPlan}/giveaway', [MembershipCardGiveawayController::class, 'give'])
            ->middleware('throttle:5,1,membership-card-giveaway')
            ->name('memberships.giveaway');
        Route::post('/memberships', [MembershipPlanController::class, 'ownerStore'])
            ->middleware('throttle:5,1,membership-plan-store')
            ->name('memberships.store');
        Route::put('/memberships/{membershipPlan}', [MembershipPlanController::class, 'ownerUpdate'])
            ->middleware('throttle:5,1,membership-plan-update')
            ->name('memberships.update');
        Route::patch('/memberships/{membershipPlan}/deactivate', [MembershipPlanController::class, 'ownerDeactivate'])
            ->middleware('throttle:5,1,membership-plan-deactivate')
            ->name('memberships.deactivate');
        Route::delete('/memberships/{membershipPlan}', [MembershipPlanController::class, 'ownerDestroy'])
            ->middleware('throttle:5,1,membership-plan-delete')
            ->name('memberships.destroy');
        Route::get('/profile', 'profile')->name('profile');
        Route::put('/profile', 'updateProfile')->middleware('throttle.admin-management:10,1')->name('profile.update');
        Route::put('/profile/password', [ProfilePasswordController::class, 'update'])
            ->middleware(['throttle.admin-management:10,1', 'throttle:5,1,profile-password:'])
            ->name('profile.password');
        Route::post('/profile/mfa/recovery-codes', [PrivilegedMfaController::class, 'regenerateRecoveryCodes'])
            ->middleware('throttle:5,1')->name('profile.mfa.recovery-codes');
        Route::get('/equipment', 'equipment')->name('equipment');
        Route::get('/customers', 'customers')->name('customers');
        Route::get('/user-access', 'userAccess')->middleware('can.access:user_access.manage')->name('user-access');
        Route::get('/announcements', 'announcements')->name('announcements');
        Route::post('/announcements', [AnnouncementController::class, 'store'])
            ->middleware('throttle:5,1,owner-announcements-store')
            ->name('announcements.store');
        Route::patch('/announcements/{announcement}/active', [AnnouncementController::class, 'setActive'])
            ->middleware('throttle:20,1,owner-announcements-active')
            ->name('announcements.active');
        Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])
            ->middleware('throttle:20,1,owner-announcements-delete')
            ->name('announcements.destroy');
        Route::get('/reports', 'reports')->name('reports');
        Route::get('/activity-logs', 'activityLogs')->name('activity-logs');
        Route::get('equipment/data', [\App\Http\Controllers\Admin\EquipmentAvailabilityController::class, 'data'])->name('equipment.data');
    });
