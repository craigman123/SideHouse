<?php

namespace App\Services;

use App\Jobs\SendMembershipCardGiveawayEmail;
use App\Models\ActivityLog;
use App\Models\CardPurchase;
use App\Models\CustomerCoupon;
use App\Models\Membership;
use App\Models\MembershipGiveaway;
use App\Models\MembershipGiveawayBatch;
use App\Models\MembershipPlan;
use App\Models\Notification;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use LogicException;
use Throwable;

class MembershipMultiPlanGiveawayService
{
    private const MAX_TOTAL_GRANTS = 100;

    private const TOKEN_LIFETIME_MINUTES = 10;

    private const TIMEZONE = 'Asia/Manila';

    public function __construct(
        private readonly MembershipGiveawayPlanRules $planRules,
        private readonly MembershipGiveawayRecipientResolver $recipientResolver,
    ) {}

    public function preview(
        User $actor,
        array $planIds,
        string $mode,
        array $emails,
        ?string $requestedExpiry,
    ): array {
        $this->assertActorRole($actor);
        $this->assertMode($mode);
        $planIds = $this->normalizePlanIds($planIds);

        $loadedPlans = MembershipPlan::query()
            ->whereIn('id', $planIds)
            ->get()
            ->keyBy('id');
        if ($loadedPlans->count() !== count($planIds)) {
            throw ValidationException::withMessages([
                'plan_ids' => 'One or more selected plans are no longer available.',
            ]);
        }

        $plans = collect($planIds)->map(fn (int $id): MembershipPlan => $loadedPlans->get($id));
        $startDate = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $snapshots = [];
        foreach ($plans as $plan) {
            $this->planRules->assertEligible($plan);
            $terms = $this->planRules->expiryTerms($plan, $startDate, $requestedExpiry);
            $snapshots[] = [
                'plan_id' => (int) $plan->id,
                'plan_type' => $plan->type,
                'plan_fingerprint' => $this->planRules->fingerprint($plan),
                'term_expiry' => $terms['term_expiry'],
                'expires_at' => $terms['expires_at'],
                'idempotency_key' => (string) Str::uuid(),
            ];
        }

        $entries = $mode === 'all'
            ? $this->recipientResolver->allCustomerEntries()
            : $this->recipientResolver->emailEntries($emails);
        if (count($planIds) * count($entries) > self::MAX_TOTAL_GRANTS) {
            throw ValidationException::withMessages([
                'plan_ids' => 'A giveaway can include no more than 100 plan and customer combinations.',
            ]);
        }

        $recipientIds = $this->recipientIds($entries);
        if ($recipientIds === []) {
            throw ValidationException::withMessages([
                'recipients' => 'No registered customer accounts were found to receive these plans.',
            ]);
        }
        $recipients = User::query()
            ->whereIn('user_id', $recipientIds)
            ->get(['user_id', 'role', 'name'])
            ->keyBy('user_id');

        $review = $this->buildPreviewReview($plans, $entries, $recipients, $startDate);
        $timestamp = now()->addMinutes(self::TOKEN_LIFETIME_MINUTES)->timestamp;
        $payload = [
            'version' => 1,
            'actor_id' => (int) $actor->user_id,
            'plan_ids' => $planIds,
            'plans' => $snapshots,
            'mode' => $mode,
            'entries' => $entries,
            'start_date' => $startDate->toDateString(),
            'expires_at_timestamp' => $timestamp,
        ];

        return [
            'confirmation_token' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
            'plans' => $plans->map(static fn (MembershipPlan $plan, int $index): array => [
                'id' => (int) $plan->id,
                'name' => $plan->name,
                'type' => $plan->type,
                'expires_at' => $snapshots[$index]['expires_at'],
            ])->values(),
            'recipient_mode' => $mode,
            'recipient_count' => count($entries),
            'requested_grants' => count($planIds) * count($entries),
            'total_grants' => $review['total_grants'],
            'preflight_skipped' => $review['skip_reasons'],
            'review_items' => $review['items'],
            'token_expires_at' => CarbonImmutable::createFromTimestamp($timestamp)->toIso8601String(),
        ];
    }

    public function give(User $actor, string $confirmationToken): array
    {
        $payload = $this->decodeToken($confirmationToken);
        if ((int) $payload['actor_id'] !== (int) $actor->user_id) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'This confirmation does not match the selected plans or recipients.',
            ]);
        }

        $recipientIds = $this->recipientIds($payload['entries']);
        $lockUserIds = collect($recipientIds)
            ->push((int) $actor->user_id)
            ->unique()
            ->sort()
            ->values()
            ->all();
        $sortedPlanIds = collect($payload['plan_ids'])->sort()->values()->all();

        try {
            $result = DB::transaction(function () use ($actor, $payload, $recipientIds, $lockUserIds, $sortedPlanIds): array {
                $lockedUsers = User::query()
                    ->whereIn('user_id', $lockUserIds)
                    ->orderBy('user_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('user_id');
                $lockedActor = $lockedUsers->get((int) $actor->user_id);
                abort_unless($lockedActor && in_array($lockedActor->role, ['admin', 'owner'], true), 403);

                $lockedPlans = MembershipPlan::query()
                    ->whereIn('id', $sortedPlanIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                if ($lockedPlans->count() !== count($payload['plan_ids'])) {
                    throw ValidationException::withMessages([
                        'plan_ids' => 'One or more selected plans are no longer available.',
                    ]);
                }

                $existingBatches = $this->existingBatches($payload);
                if ($existingBatches->count() === count($payload['plan_ids'])) {
                    return $this->existingResult($payload, $existingBatches, $lockedPlans);
                }
                if ($existingBatches->isNotEmpty()) {
                    throw new LogicException('A multi-plan giveaway has an incomplete set of committed batches.');
                }

                foreach ($payload['plans'] as $snapshot) {
                    $plan = $lockedPlans->get((int) $snapshot['plan_id']);
                    $this->planRules->assertEligible($plan);
                    $this->planRules->assertTokenTerms([
                        'start_date' => $payload['start_date'],
                        'term_expiry' => $snapshot['term_expiry'],
                        'expires_at' => $snapshot['expires_at'],
                        'plan_fingerprint' => $snapshot['plan_fingerprint'],
                    ], $plan);
                    if ($plan->type === 'coupon' && $snapshot['expires_at'] === null) {
                        $this->planRules->assertCouponExpiryColumnNullable();
                    }
                }

                $state = $this->lockEligibilityState($recipientIds, $payload, $lockedPlans);
                $batches = [];
                $mailRecipients = [];
                $totalGiven = 0;
                $totalSkipped = 0;
                $combinedSkipReasons = [];
                $batchResults = [];

                foreach ($payload['plans'] as $snapshot) {
                    $plan = $lockedPlans->get((int) $snapshot['plan_id']);
                    $batch = MembershipGiveawayBatch::query()->create([
                        'idempotency_key' => $snapshot['idempotency_key'],
                        'given_by_user_id' => $lockedActor->user_id,
                        'membership_plan_id' => $plan->id,
                        'recipient_mode' => $payload['mode'],
                        'requested_count' => count($payload['entries']),
                    ]);

                    $givenCount = 0;
                    $skipReasons = [];
                    foreach ($payload['entries'] as $entry) {
                        if ($entry['reason'] !== null) {
                            $this->incrementReason($skipReasons, $entry['reason']);
                            continue;
                        }

                        $recipientId = (int) $entry['user_id'];
                        $recipient = $lockedUsers->get($recipientId);
                        if (! $recipient || $recipient->role !== 'user') {
                            $this->incrementReason($skipReasons, 'not_customer');
                            continue;
                        }

                        $reason = $this->skipReason($plan, $recipientId, $state);
                        if ($reason !== null) {
                            $this->incrementReason($skipReasons, $reason);
                            continue;
                        }

                        $mailRecipients[] = $this->createGiveaway(
                            $lockedActor,
                            $recipient,
                            $plan,
                            $batch,
                            $snapshot['expires_at'],
                            $payload['start_date'],
                        );
                        $givenCount++;
                        if ($plan->type === 'card') {
                            $state['active_card_owners'][$recipientId] = true;
                        } else {
                            $state['held_coupon_owners'][$this->pairKey((int) $plan->id, $recipientId)] = true;
                        }
                    }

                    $skippedCount = count($payload['entries']) - $givenCount;
                    $batch->update([
                        'given_count' => $givenCount,
                        'skipped_count' => $skippedCount,
                    ]);
                    ActivityLogger::logStrict(
                        'membership.giveaway_batch',
                        "Membership multi-plan giveaway batch #{$batch->id} completed: {$givenCount} given, {$skippedCount} skipped.",
                        actor: $lockedActor,
                        subject: $batch,
                        properties: [
                            'membership_plan_id' => $plan->id,
                            'batch_id' => $batch->id,
                            'recipient_mode' => $payload['mode'],
                            'requested_count' => count($payload['entries']),
                            'given_count' => $givenCount,
                            'skipped_count' => $skippedCount,
                            'skip_reasons' => $skipReasons,
                            'expires_at' => $snapshot['expires_at'],
                            'multi_plan_giveaway' => true,
                        ],
                    );

                    $batches[] = $batch;
                    $batchResults[] = [
                        'plan_id' => (int) $plan->id,
                        'batch_id' => (int) $batch->id,
                        'given' => $givenCount,
                        'skipped' => $skippedCount,
                        'skip_reasons' => $skipReasons,
                    ];
                    $totalGiven += $givenCount;
                    $totalSkipped += $skippedCount;
                    $this->mergeCounts($combinedSkipReasons, $skipReasons);
                }

                return [
                    'idempotent' => false,
                    'given' => $totalGiven,
                    'skipped' => $totalSkipped,
                    'skip_reasons' => $combinedSkipReasons,
                    'batches' => $batchResults,
                    'mail_recipients' => $mailRecipients,
                ];
            }, 3);
        } catch (QueryException $exception) {
            if (! $this->isUniqueConflict($exception)) {
                throw $exception;
            }

            $result = DB::transaction(function () use ($actor, $payload, $sortedPlanIds): ?array {
                $lockedActor = User::query()
                    ->whereKey($actor->user_id)
                    ->lockForUpdate()
                    ->first();
                abort_unless($lockedActor && in_array($lockedActor->role, ['admin', 'owner'], true), 403);

                $plans = MembershipPlan::query()
                    ->whereIn('id', $sortedPlanIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $batches = $this->existingBatches($payload);
                if ($batches->count() !== count($payload['plan_ids'])) {
                    return null;
                }

                return $this->existingResult($payload, $batches, $plans);
            });
            if ($result === null) {
                throw $exception;
            }
        }

        if (! $result['idempotent']) {
            $this->dispatchNotifications($result['mail_recipients']);
        }

        unset($result['mail_recipients']);

        return $result;
    }

    private function buildPreviewReview(
        Collection $plans,
        array $entries,
        Collection $recipients,
        CarbonImmutable $startDate,
    ): array {
        $planIds = $plans->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $recipientIds = $this->recipientIds($entries);
        $cardPlanIds = $plans->where('type', 'card')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $couponPlanIds = $plans->where('type', 'coupon')->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $activeCardOwners = $recipientIds === [] || $cardPlanIds === []
            ? []
            : Membership::query()
                ->whereIn('user_id', $recipientIds)
                ->where('status', 'active')
                ->whereDate('expiry_date', '>=', $startDate->toDateString())
                ->whereHas('plan', static fn ($query) => $query->where('type', 'card'))
                ->pluck('user_id')
                ->mapWithKeys(static fn ($id): array => [(int) $id => true])
                ->all();

        $pendingPurchases = $recipientIds === [] || $cardPlanIds === []
            ? []
            : CardPurchase::query()
                ->whereIn('user_id', $recipientIds)
                ->whereIn('membership_plan_id', $cardPlanIds)
                ->where('status', 'pending')
                ->get(['user_id', 'membership_plan_id'])
                ->mapWithKeys(fn (CardPurchase $purchase): array => [
                    $this->pairKey((int) $purchase->membership_plan_id, (int) $purchase->user_id) => true,
                ])
                ->all();

        $heldCoupons = $recipientIds === [] || $couponPlanIds === []
            ? []
            : CustomerCoupon::query()
                ->whereIn('user_id', $recipientIds)
                ->whereIn('membership_plan_id', $couponPlanIds)
                ->whereIn('status', [CustomerCoupon::STATUS_AVAILABLE, CustomerCoupon::STATUS_RESERVED])
                ->get(['user_id', 'membership_plan_id', 'status', 'expires_at']);
        $heldCouponOwners = [];
        foreach ($heldCoupons as $coupon) {
            if (
                $coupon->status === CustomerCoupon::STATUS_AVAILABLE
                && $coupon->expires_at !== null
                && $coupon->expires_at->toDateString() < $startDate->toDateString()
            ) {
                continue;
            }
            $heldCouponOwners[$this->pairKey((int) $coupon->membership_plan_id, (int) $coupon->user_id)] = true;
        }

        $items = [];
        $skipReasons = [];
        $totalGrants = 0;
        foreach ($plans as $plan) {
            foreach ($entries as $entry) {
                if ($entry['reason'] !== null) {
                    $this->incrementReason($skipReasons, $entry['reason']);
                    continue;
                }

                $recipientId = (int) $entry['user_id'];
                $recipient = $recipients->get($recipientId);
                $reason = null;
                if (! $recipient || $recipient->role !== 'user') {
                    $reason = 'not_customer';
                } elseif (
                    $plan->type === 'card'
                    && isset($activeCardOwners[$recipientId])
                ) {
                    $reason = 'already_active_card';
                } elseif (
                    $plan->type === 'card'
                    && isset($pendingPurchases[$this->pairKey((int) $plan->id, $recipientId)])
                ) {
                    $reason = 'pending_purchase';
                } elseif (
                    $plan->type === 'coupon'
                    && isset($heldCouponOwners[$this->pairKey((int) $plan->id, $recipientId)])
                ) {
                    $reason = 'held_coupon';
                }

                if ($reason === null) {
                    $totalGrants++;
                    if ($plan->type === 'card') {
                        $activeCardOwners[$recipientId] = true;
                    } else {
                        $heldCouponOwners[$this->pairKey((int) $plan->id, $recipientId)] = true;
                    }
                } else {
                    $this->incrementReason($skipReasons, $reason);
                }

                $items[] = [
                    'plan_id' => (int) $plan->id,
                    'plan_name' => $plan->name,
                    'plan_type' => $plan->type,
                    'recipient_name' => $recipient?->name ?? 'Customer',
                    'status' => $reason === null ? 'grant' : 'skipped',
                    'reason' => $reason,
                ];
            }
        }

        return [
            'items' => $items,
            'total_grants' => $totalGrants,
            'skip_reasons' => $skipReasons,
        ];
    }

    private function lockEligibilityState(array $recipientIds, array $payload, Collection $plans): array
    {
        $cardPlanIds = $plans->where('type', 'card')->keys()->map(static fn ($id): int => (int) $id)->all();
        $couponPlanIds = $plans->where('type', 'coupon')->keys()->map(static fn ($id): int => (int) $id)->all();

        $activeCardOwners = $recipientIds === [] || $cardPlanIds === []
            ? []
            : Membership::query()
                ->whereIn('user_id', $recipientIds)
                ->where('status', 'active')
                ->whereDate('expiry_date', '>=', $payload['start_date'])
                ->whereHas('plan', static fn ($query) => $query->where('type', 'card'))
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('user_id')
                ->mapWithKeys(static fn ($id): array => [(int) $id => true])
                ->all();

        $pendingPurchases = $recipientIds === [] || $cardPlanIds === []
            ? []
            : CardPurchase::query()
                ->whereIn('user_id', $recipientIds)
                ->whereIn('membership_plan_id', $cardPlanIds)
                ->where('status', 'pending')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['user_id', 'membership_plan_id'])
                ->mapWithKeys(fn (CardPurchase $purchase): array => [
                    $this->pairKey((int) $purchase->membership_plan_id, (int) $purchase->user_id) => true,
                ])
                ->all();

        $heldCouponOwners = [];
        if ($recipientIds !== [] && $couponPlanIds !== []) {
            $heldCoupons = CustomerCoupon::query()
                ->whereIn('user_id', $recipientIds)
                ->whereIn('membership_plan_id', $couponPlanIds)
                ->whereIn('status', [CustomerCoupon::STATUS_AVAILABLE, CustomerCoupon::STATUS_RESERVED])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($heldCoupons as $coupon) {
                if (
                    $coupon->status === CustomerCoupon::STATUS_AVAILABLE
                    && $coupon->expires_at !== null
                    && $coupon->expires_at->toDateString() < $payload['start_date']
                ) {
                    $coupon->update(['status' => CustomerCoupon::STATUS_EXPIRED]);
                    continue;
                }

                $heldCouponOwners[$this->pairKey((int) $coupon->membership_plan_id, (int) $coupon->user_id)] = true;
            }
        }

        return [
            'active_card_owners' => $activeCardOwners,
            'pending_purchases' => $pendingPurchases,
            'held_coupon_owners' => $heldCouponOwners,
        ];
    }

    private function skipReason(MembershipPlan $plan, int $recipientId, array $state): ?string
    {
        if ($plan->type === 'card' && isset($state['active_card_owners'][$recipientId])) {
            return 'already_active_card';
        }

        if (
            $plan->type === 'card'
            && isset($state['pending_purchases'][$this->pairKey((int) $plan->id, $recipientId)])
        ) {
            return 'pending_purchase';
        }

        if (
            $plan->type === 'coupon'
            && isset($state['held_coupon_owners'][$this->pairKey((int) $plan->id, $recipientId)])
        ) {
            return 'held_coupon';
        }

        return null;
    }

    private function createGiveaway(
        User $actor,
        User $recipient,
        MembershipPlan $plan,
        MembershipGiveawayBatch $batch,
        ?string $expiresAt,
        string $startDate,
    ): array {
        $membership = $plan->type === 'card'
            ? Membership::query()->create([
                'user_id' => $recipient->user_id,
                'membership_plan_id' => $plan->id,
                'start_date' => $startDate,
                'expiry_date' => $expiresAt,
                'status' => 'active',
            ])
            : null;

        $giveaway = MembershipGiveaway::query()->create([
            'batch_id' => $batch->id,
            'recipient_user_id' => $recipient->user_id,
            'membership_plan_id' => $plan->id,
            'membership_id' => $membership?->id,
            'expires_at' => $expiresAt,
            'status' => 'active',
        ]);

        $customerCoupon = null;
        if ($plan->type === 'coupon') {
            $customerCoupon = CustomerCoupon::query()->create([
                'user_id' => $recipient->user_id,
                'membership_plan_id' => $plan->id,
                'membership_giveaway_id' => $giveaway->id,
                'discount_type' => $plan->discount_type,
                'discount_value' => $plan->discount_value,
                'expires_at' => $expiresAt,
                'status' => CustomerCoupon::STATUS_AVAILABLE,
            ]);
        }

        $itemTypeLabel = $plan->type === 'coupon' ? 'coupon' : 'membership card';
        ActivityLogger::logStrict(
            'membership.giveaway',
            "Membership {$itemTypeLabel} plan #{$plan->id} was given to customer #{$recipient->user_id}.",
            actor: $actor,
            subject: $recipient,
            properties: [
                'membership_plan_id' => $plan->id,
                'batch_id' => $batch->id,
                'giveaway_id' => $giveaway->id,
                ...($membership
                    ? ['membership_id' => $membership->id]
                    : ['customer_coupon_id' => $customerCoupon->id]),
                'expires_at' => $expiresAt,
                'outcome' => 'given',
                'multi_plan_giveaway' => true,
            ],
        );

        return [
            'user_id' => (int) $recipient->user_id,
            'email' => $recipient->email,
            'name' => $recipient->name,
            'membership_id' => $membership?->id,
            'customer_coupon_id' => $customerCoupon?->id,
            'giveaway_id' => (int) $giveaway->id,
            'plan_name' => $plan->name,
            'plan_type' => $plan->type,
            'expires_at' => $expiresAt,
        ];
    }

    private function dispatchNotifications(array $recipients): void
    {
        foreach ($recipients as $recipient) {
            $itemLabel = $recipient['plan_type'] === 'coupon' ? 'coupon' : 'membership card';
            $validity = $recipient['expires_at'] === null
                ? 'with no expiry'
                : 'valid through '.CarbonImmutable::parse($recipient['expires_at'], self::TIMEZONE)->format('M j, Y');
            $body = sprintf(
                'You received the %s %s, %s. View it in My membership.',
                $recipient['plan_name'],
                $itemLabel,
                $validity,
            );

            try {
                NotificationService::notify(
                    $recipient['user_id'],
                    Notification::TYPE_MEMBERSHIP_GIVEAWAY,
                    $recipient['plan_type'] === 'coupon'
                        ? 'You received a membership coupon'
                        : 'You received a membership card',
                    $body,
                    [
                        'membership_giveaway_id' => $recipient['giveaway_id'],
                        ...($recipient['membership_id'] !== null
                            ? ['membership_id' => $recipient['membership_id']]
                            : ['customer_coupon_id' => $recipient['customer_coupon_id']]),
                    ],
                );
            } catch (Throwable $exception) {
                Log::error('Membership multi-plan giveaway notification failed.', [
                    'giveaway_id' => $recipient['giveaway_id'],
                    'exception' => $exception::class,
                ]);
            }

            try {
                SendMembershipCardGiveawayEmail::dispatch(
                    $recipient['email'],
                    $recipient['name'],
                    $recipient['plan_name'],
                    $recipient['expires_at'],
                    $recipient['giveaway_id'],
                    $recipient['plan_type'],
                );
            } catch (Throwable $exception) {
                Log::error('Membership multi-plan giveaway email dispatch failed.', [
                    'giveaway_id' => $recipient['giveaway_id'],
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    private function existingBatches(array $payload): Collection
    {
        $keys = array_column($payload['plans'], 'idempotency_key');

        return MembershipGiveawayBatch::query()
            ->whereIn('idempotency_key', $keys)
            ->get()
            ->keyBy('idempotency_key');
    }

    private function existingResult(array $payload, Collection $batches, Collection $plans): array
    {
        $batchResults = [];
        $given = 0;
        $skipped = 0;
        $skipReasons = [];

        foreach ($payload['plans'] as $snapshot) {
            $batch = $batches->get($snapshot['idempotency_key']);
            if (! $batch || (int) $batch->membership_plan_id !== (int) $snapshot['plan_id']) {
                throw new LogicException('The idempotency key is bound to an unexpected membership plan.');
            }
            $summary = ActivityLog::query()
                ->where('action', 'membership.giveaway_batch')
                ->where('subject_id', (string) $batch->id)
                ->latest('id')
                ->first();
            $planSkipReasons = $summary?->properties['skip_reasons'] ?? [];
            $plan = $plans->get((int) $snapshot['plan_id']);

            $batchResults[] = [
                'plan_id' => (int) $snapshot['plan_id'],
                'plan_name' => $plan?->name,
                'batch_id' => (int) $batch->id,
                'given' => (int) $batch->given_count,
                'skipped' => (int) $batch->skipped_count,
                'skip_reasons' => $planSkipReasons,
            ];
            $given += (int) $batch->given_count;
            $skipped += (int) $batch->skipped_count;
            $this->mergeCounts($skipReasons, $planSkipReasons);
        }

        return [
            'idempotent' => true,
            'given' => $given,
            'skipped' => $skipped,
            'skip_reasons' => $skipReasons,
            'batches' => $batchResults,
        ];
    }

    private function decodeToken(string $token): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException|JsonException $exception) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'This confirmation is invalid. Review the giveaway and try again.',
            ]);
        }

        if (
            ! is_array($payload)
            || ($payload['version'] ?? null) !== 1
            || ! is_array($payload['plan_ids'] ?? null)
            || ! is_array($payload['plans'] ?? null)
            || ! is_array($payload['entries'] ?? null)
            || ! in_array($payload['mode'] ?? null, ['selected', 'all'], true)
            || count($payload['plan_ids']) < 1
            || count($payload['plan_ids']) > self::MAX_TOTAL_GRANTS
            || count($payload['entries']) < 1
            || count($payload['entries']) > MembershipGiveawayRecipientResolver::MAX_RECIPIENTS
            || count($payload['plan_ids']) * count($payload['entries']) > self::MAX_TOTAL_GRANTS
            || count($payload['plans']) !== count($payload['plan_ids'])
            || ! is_numeric($payload['expires_at_timestamp'] ?? null)
            || (int) $payload['expires_at_timestamp'] < now()->timestamp
        ) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'This confirmation has expired. Review the giveaway and try again.',
            ]);
        }

        $planIds = $this->normalizePlanIds($payload['plan_ids']);
        if ($planIds !== array_map('intval', $payload['plan_ids'])) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'This confirmation is invalid. Review the giveaway and try again.',
            ]);
        }

        $snapshotIds = [];
        $keys = [];
        foreach ($payload['plans'] as $snapshot) {
            if (
                ! is_array($snapshot)
                || ! is_numeric($snapshot['plan_id'] ?? null)
                || ! is_string($snapshot['plan_type'] ?? null)
                || ! is_string($snapshot['plan_fingerprint'] ?? null)
                || ! array_key_exists('term_expiry', $snapshot)
                || ! array_key_exists('expires_at', $snapshot)
                || ! Str::isUuid((string) ($snapshot['idempotency_key'] ?? ''))
            ) {
                throw ValidationException::withMessages([
                    'confirmation_token' => 'This confirmation is invalid. Review the giveaway and try again.',
                ]);
            }
            $snapshotIds[] = (int) $snapshot['plan_id'];
            $keys[] = $snapshot['idempotency_key'];
        }
        if (
            $snapshotIds !== $planIds
            || count(array_unique($keys)) !== count($keys)
            || ! is_numeric($payload['actor_id'] ?? null)
            || ! is_string($payload['start_date'] ?? null)
        ) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'This confirmation is invalid. Review the giveaway and try again.',
            ]);
        }
        foreach ($payload['entries'] as $entry) {
            if (
                ! is_array($entry)
                || ! array_key_exists('user_id', $entry)
                || ! array_key_exists('reason', $entry)
                || ($entry['user_id'] !== null && ! is_numeric($entry['user_id']))
                || ($entry['reason'] !== null && ! is_string($entry['reason']))
            ) {
                throw ValidationException::withMessages([
                    'confirmation_token' => 'This confirmation is invalid. Review the giveaway and try again.',
                ]);
            }
        }

        return $payload;
    }

    private function normalizePlanIds(array $planIds): array
    {
        if (
            $planIds === []
            || count($planIds) > self::MAX_TOTAL_GRANTS
            || count(array_filter(
                $planIds,
                static fn ($id): bool => filter_var($id, FILTER_VALIDATE_INT) === false
                    || (int) $id < 1,
            )) > 0
        ) {
            throw ValidationException::withMessages([
                'plan_ids' => 'Select one or more valid plans.',
            ]);
        }

        $normalized = array_map('intval', $planIds);
        if (count(array_unique($normalized)) !== count($normalized)) {
            throw ValidationException::withMessages([
                'plan_ids' => 'A plan can only be selected once.',
            ]);
        }

        return $normalized;
    }

    private function assertMode(string $mode): void
    {
        if (! in_array($mode, ['selected', 'all'], true)) {
            throw ValidationException::withMessages([
                'mode' => 'Choose customers by email or all customers.',
            ]);
        }
    }

    private function assertActorRole(User $actor): void
    {
        abort_unless(in_array($actor->role, ['admin', 'owner'], true), 403);
    }

    private function recipientIds(array $entries): array
    {
        return collect($entries)
            ->pluck('user_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function pairKey(int $planId, int $userId): string
    {
        return $planId.':'.$userId;
    }

    private function incrementReason(array &$counts, string $reason): void
    {
        $counts[$reason] = ($counts[$reason] ?? 0) + 1;
    }

    private function mergeCounts(array &$destination, array $source): void
    {
        foreach ($source as $reason => $count) {
            $destination[$reason] = ($destination[$reason] ?? 0) + (int) $count;
        }
    }

    private function isUniqueConflict(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();

        return in_array($sqlState, ['23000', '23505'], true);
    }
}
