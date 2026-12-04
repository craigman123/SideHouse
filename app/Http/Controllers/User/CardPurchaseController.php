<?php

namespace App\Http\Controllers\User;

use App\Enums\CreditReason;
use App\Http\Controllers\Controller;
use App\Models\CardPurchase;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MembershipProfile;
use App\Models\PaymentReference;
use App\Models\User;
use App\Services\CreditService;
use App\Services\UserAccessService;
use App\Support\CardPlanPurchaseRules;
use App\Support\CardPurchaseQuote;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CardPurchaseController extends Controller
{
    private const HOLD_MINUTES = 15;

    public function store(
        Request $request,
        CreditService $creditService,
        UserAccessService $userAccess
    ): JsonResponse {
        $user = $request->user();
        if (! $user || $userAccess->isRealAdmin($user, $request) || $userAccess->realRole($user) !== 'user') {
            return response()->json([
                'message' => 'Switch back to your own account to purchase a Card.',
            ], 403);
        }

        $validated = $request->validate([
            'membership_plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
            'use_credits' => ['sometimes', 'boolean'],
        ]);
        $useCredits = (bool) ($validated['use_credits'] ?? true);

        $result = DB::transaction(function () use ($user, $validated, $useCredits, $creditService): array {
            User::query()->whereKey($user->user_id)->lockForUpdate()->firstOrFail();
            $plan = MembershipPlan::query()
                ->whereKey($validated['membership_plan_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($plan->type !== 'card') {
                return ['error' => 'Coupon plans can only be given and cannot be purchased.', 'status_code' => 422];
            }

            if (! MembershipProfile::query()->where('user_id', $user->user_id)->exists()) {
                return ['error' => 'Join as a member before purchasing a Card.', 'status_code' => 403];
            }

            $pending = CardPurchase::query()
                ->where('user_id', $user->user_id)
                ->where('membership_plan_id', $plan->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            if ($pending) {
                return ['purchase' => $pending, 'existing' => true];
            }

            $activeMembership = Membership::query()
                ->where('user_id', $user->user_id)
                ->where('membership_plan_id', $plan->id)
                ->where('status', 'active')
                ->whereDate('expiry_date', '>=', CarbonImmutable::now('Asia/Manila')->toDateString())
                ->lockForUpdate()
                ->first();

            if ($activeMembership) {
                return ['error' => 'You already have an active Card for this plan.', 'status_code' => 409];
            }

            if (! CardPlanPurchaseRules::isOnlinePurchasable($plan)) {
                return ['error' => 'This Card plan is not available for online purchase.', 'status_code' => 422];
            }

            $quote = CardPurchaseQuote::calculate($plan, $user, $creditService, $useCredits);
            if (! $quote['payment_available']) {
                return [
                    'error' => $quote['payment_warning'],
                    'status_code' => 422,
                ];
            }

            $purchasedAt = CarbonImmutable::now('Asia/Manila');
            $amountDue = $quote['amount_due'];
            $isPaid = $quote['amount_due_cents'] === 0;
            $expiryDate = $plan->expiry_date
                ? $plan->expiry_date->format('Y-m-d')
                : ($isPaid
                    ? $purchasedAt->addDays(max(0, (int) $plan->duration_days))->toDateString()
                    : null);
            $checkoutKey = hash('sha256', 'card-purchase:'.Str::uuid());

            $paymentReference = PaymentReference::query()->create([
                'payment_method' => 'qrph',
                'amount' => $amountDue,
                'confirmed_at' => $isPaid ? $purchasedAt : null,
                'given_used' => $quote['given_used'],
                'reserved_used' => $quote['reserved_used'],
                'cash_due' => $amountDue,
                'cash_paid' => 0,
                'credit_status' => $quote['credits_applied'] > 0
                    ? ($isPaid ? 'paid' : 'held')
                    : 'none',
                'credit_held_at' => $quote['credits_applied'] > 0 && ! $isPaid ? $purchasedAt : null,
                'credit_checkout_key' => $checkoutKey,
            ]);

            $purchase = CardPurchase::query()->create([
                'user_id' => $user->user_id,
                'membership_plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'plan_price' => $quote['price_cents'] / 100,
                'discount_type' => $plan->discount_type,
                'discount_value' => $plan->discount_value,
                'expiry_date' => $expiryDate,
                'duration_days' => max(0, (int) $plan->duration_days),
                'credits_applied' => $quote['credits_applied'],
                'amount_due' => $amountDue,
                'status' => $isPaid ? 'paid' : 'pending',
                'payment_reference_id' => $paymentReference->id,
                'paid_at' => $isPaid ? $purchasedAt : null,
                'expires_at' => $isPaid ? null : $purchasedAt->addMinutes(self::HOLD_MINUTES),
            ]);

            if ($quote['credits_applied'] > 0) {
                $hold = $creditService->debitForCheckout(
                    $user,
                    $quote['given_used'],
                    $quote['reserved_used'],
                    $paymentReference,
                    null,
                    CreditReason::CardPurchase
                );
                $purchase->update(['credit_hold_id' => $hold->id]);
            }

            if ($isPaid) {
                $membership = Membership::query()->create([
                    'user_id' => $user->user_id,
                    'membership_plan_id' => $plan->id,
                    'start_date' => $purchasedAt->toDateString(),
                    'expiry_date' => $expiryDate,
                    'status' => 'active',
                ]);
                $purchase->update(['membership_id' => $membership->id]);
            }

            return ['purchase' => $purchase->fresh(), 'existing' => false];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['status_code']);
        }

        /** @var CardPurchase $purchase */
        $purchase = $result['purchase'];
        if ($purchase->status === 'paid') {
            $request->session()->flash('success', 'Discount acquired.');

            return response()->json([
                'status' => 'paid',
                'message' => 'Discount acquired.',
                'redirect_url' => route('user.membership'),
            ], 201);
        }

        return response()->json([
            'status' => 'pending',
            'purchase_id' => $purchase->id,
            'waiting_url' => route('user.membership.card-purchases.waiting', ['purchase' => $purchase->id]),
            'existing' => $result['existing'],
        ], $result['existing'] ? 200 : 201);
    }

    public function waiting(Request $request, CardPurchase $purchase, UserAccessService $userAccess)
    {
        abort_unless($this->ownsPurchase($request, $purchase, $userAccess), 403);

        if ($purchase->status === 'paid' && $purchase->membership_id !== null) {
            return redirect()->route('user.membership.card-purchases.confirmation', ['purchase' => $purchase->id]);
        }

        return response()
            ->view('user.membership.card-purchase-waiting', [
                'purchase' => $purchase->load('paymentReference'),
                'statusUrl' => route('user.membership.card-purchases.status', ['purchase' => $purchase->id]),
                'qrUrl' => route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]),
                'membershipUrl' => route('user.membership'),
                'confirmationUrl' => route('user.membership.card-purchases.confirmation', ['purchase' => $purchase->id]),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function confirmation(Request $request, CardPurchase $purchase, UserAccessService $userAccess)
    {
        abort_unless($this->ownsPurchase($request, $purchase, $userAccess), 404);
        abort_unless($purchase->status === 'paid', 404);

        $purchase->load(['paymentReference', 'membership']);
        abort_unless(
            $purchase->paymentReference?->confirmed_at !== null && $purchase->membership !== null,
            404,
        );

        $receiptNumber = $purchase->paymentReference->receipt?->receipt_number;
        $paymentReferenceCode = trim((string) $purchase->paymentReference->payment_reference);
        $isProviderIdentifier = preg_match('/^(?:pi|pay|pm|client|tok|cs|qrph)_/i', $paymentReferenceCode) === 1;
        $displayReference = $receiptNumber
            ?: ($paymentReferenceCode !== '' && ! $isProviderIdentifier
                ? $paymentReferenceCode
                : 'CP-'.str_pad((string) $purchase->id, 6, '0', STR_PAD_LEFT));

        return response()
            ->view('user.membership.card-purchase-confirmation', [
                'purchase' => $purchase,
                'paymentReference' => $purchase->paymentReference,
                'membership' => $purchase->membership,
                'displayReference' => $displayReference,
                'membershipUrl' => route('user.membership'),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function status(Request $request, CardPurchase $purchase, UserAccessService $userAccess): JsonResponse
    {
        if (! $this->ownsPurchase($request, $purchase, $userAccess)) {
            return response()->json(['message' => 'Card purchase not found.'], 404);
        }

        return response()->json([
            'status' => $purchase->status,
            'expires_at' => $purchase->expires_at?->toIso8601String(),
        ]);
    }

    private function ownsPurchase(Request $request, CardPurchase $purchase, UserAccessService $userAccess): bool
    {
        $user = $request->user();

        return $user
            && ! $userAccess->isRealAdmin($user, $request)
            && $userAccess->realRole($user) === 'user'
            && (int) $purchase->user_id === (int) $user->user_id;
    }
}
