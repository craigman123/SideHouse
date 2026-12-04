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
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Throwable;

class MembershipCardGiveawayService
{
    private const MAX_RECIPIENTS = 100;

    private const TOKEN_LIFETIME_MINUTES = 10;

    private const TIMEZONE = 'Asia/Manila';

    public function preview(
        User $actor,
        MembershipPlan $plan,
        string $mode,
        array $emails,
        ?string $requestedExpiry
    ): array {
        abort_unless(in_array($actor->role, ['admin', 'owner'], true), 403);
        $this->assertGiveawayPlan($plan);

        if (! in_array($mode, ['selected', 'all'], true)) {
            throw ValidationException::withMessages(['mode' => 'Choose customers by email or all customers.']);
        }

        $startDate = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $terms = app(MembershipGiveawayPlanRules::class)->expiryTerms($plan, $startDate, $requestedExpiry);

        $entries = $mode === 'all'
            ? $this->allCustomerEntries()
            : $this->emailEntries($emails);

        if (count(array_filter($entries, static fn (array $entry): bool => $entry['user_id'] !== null)) === 0) {
            throw ValidationException::withMessages([
                'recipients' => 'No registered customer accounts were found to receive this item.',
            ]);
        }

        $confirmationId = (string) Str::uuid();
        $payload = [
            'actor_id' => (int) $actor->user_id,
            'plan_id' => (int) $plan->id,
            'plan_type' => $plan->type,
            'mode' => $mode,
            'entries' => $entries,
            'start_date' => $startDate->toDateString(),
            'term_expiry' => $terms['term_expiry'],
            'expires_at' => $terms['expires_at'],
            'plan_fingerprint' => $this->planFingerprint($plan),
            'idempotency_key' => $confirmationId,
            'expires_at_timestamp' => now()->addMinutes(self::TOKEN_LIFETIME_MINUTES)->timestamp,
        ];

        $skipCounts = collect($entries)
            ->whereNotNull('reason')
            ->countBy('reason')
            ->all();

        return [
            'confirmation_token' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
            'card' => [
                'id' => $plan->id,
                'name' => $plan->name,
            ],
            'plan_type' => $plan->type,
            'recipient_mode' => $mode,
            'recipient_count' => count($entries),
            'preflight_skipped' => $skipCounts,
            'expires_at' => $terms['expires_at'],
            'token_expires_at' => CarbonImmutable::createFromTimestamp($payload['expires_at_timestamp'])->toIso8601String(),
        ];
    }

    public function give(User $actor, MembershipPlan $plan, string $confirmationToken): array
    {
        $payload = $this->decodeToken($confirmationToken);
        $this->assertTokenBinding($payload, $actor, $plan);

        $recipientIds = collect($payload['entries'])
            ->pluck('user_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
        $lockIds = collect($recipientIds)
            ->push((int) $actor->user_id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $result = DB::transaction(function () use ($actor, $plan, $payload, $recipientIds, $lockIds): array {
            $lockedUsers = User::query()
                ->whereIn('user_id', $lockIds)
                ->orderBy('user_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            $lockedActor = $lockedUsers->get((int) $actor->user_id);
            abort_unless($lockedActor && in_array($lockedActor->role, ['admin', 'owner'], true), 403);

            $lockedPlan = MembershipPlan::query()
                ->whereKey($plan->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertGiveawayPlan($lockedPlan);
            $this->assertTokenPlanTerms($payload, $lockedPlan);
            if ($lockedPlan->type === 'coupon' && $payload['expires_at'] === null) {
                $this->assertCouponExpiryColumnNullable();
            }

            $existingBatch = MembershipGiveawayBatch::query()
                ->where('idempotency_key', $payload['idempotency_key'])
                ->first();
            if ($existingBatch) {
                return $this->existingResult($existingBatch);
            }

            $batch = MembershipGiveawayBatch::query()->create([
                'idempotency_key' => $payload['idempotency_key'],
                'given_by_user_id' => $lockedActor->user_id,
                'membership_plan_id' => $lockedPlan->id,
                'recipient_mode' => $payload['mode'],
                'requested_count' => count($payload['entries']),
            ]);

            $activeCardOwners = $lockedPlan->type !== 'card' || $recipientIds === []
                ? collect()
                : Membership::query()
                    ->whereIn('user_id', $recipientIds)
                    ->where('status', 'active')
                    ->whereDate('expiry_date', '>=', $payload['start_date'])
                    ->whereHas('plan', fn ($query) => $query->where('type', 'card'))
                    ->lockForUpdate()
                    ->pluck('user_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->unique();

            $pendingPurchaseOwners = $lockedPlan->type !== 'card' || $recipientIds === []
                ? collect()
                : CardPurchase::query()
                    ->whereIn('user_id', $recipientIds)
                    ->where('membership_plan_id', $lockedPlan->id)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->pluck('user_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->unique();

            $heldCouponOwners = collect();
            if ($lockedPlan->type === 'coupon' && $recipientIds !== []) {
                $heldCoupons = CustomerCoupon::query()
                    ->whereIn('user_id', $recipientIds)
                    ->where('membership_plan_id', $lockedPlan->id)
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
                    }
                }

                $heldCouponOwners = $heldCoupons
                    ->reject(fn (CustomerCoupon $coupon): bool => $coupon->status === CustomerCoupon::STATUS_EXPIRED)
                    ->pluck('user_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->unique();
            }

            $skipCounts = [];
            $givenCount = 0;
            $mailRecipients = [];
            foreach ($payload['entries'] as $entry) {
                if ($entry['reason'] !== null) {
                    $this->incrementReason($skipCounts, $entry['reason']);
                    continue;
                }

                $recipientId = (int) $entry['user_id'];
                $recipient = $lockedUsers->get($recipientId);
                if (! $recipient || $recipient->role !== 'user') {
                    $this->incrementReason($skipCounts, 'not_customer');
                    continue;
                }

                if ($lockedPlan->type === 'card' && $activeCardOwners->contains($recipientId)) {
                    $this->incrementReason($skipCounts, 'already_active_card');
                    continue;
                }

                if ($lockedPlan->type === 'card' && $pendingPurchaseOwners->contains($recipientId)) {
                    $this->incrementReason($skipCounts, 'pending_purchase');
                    continue;
                }

                if ($lockedPlan->type === 'coupon' && $heldCouponOwners->contains($recipientId)) {
                    $this->incrementReason($skipCounts, 'held_coupon');
                    continue;
                }

                $membership = $lockedPlan->type === 'card'
                    ? Membership::query()->create([
                        'user_id' => $recipientId,
                        'membership_plan_id' => $lockedPlan->id,
                        'start_date' => $payload['start_date'],
                        'expiry_date' => $payload['expires_at'],
                        'status' => 'active',
                    ])
                    : null;

                $giveaway = MembershipGiveaway::query()->create([
                    'batch_id' => $batch->id,
                    'recipient_user_id' => $recipientId,
                    'membership_plan_id' => $lockedPlan->id,
                    'membership_id' => $membership?->id,
                    'expires_at' => $payload['expires_at'],
                    'status' => 'active',
                ]);

                $customerCoupon = null;
                if ($lockedPlan->type === 'coupon') {
                    $customerCoupon = CustomerCoupon::query()->create([
                        'user_id' => $recipientId,
                        'membership_plan_id' => $lockedPlan->id,
                        'membership_giveaway_id' => $giveaway->id,
                        'discount_type' => $lockedPlan->discount_type,
                        'discount_value' => $lockedPlan->discount_value,
                        'expires_at' => $payload['expires_at'],
                        'status' => CustomerCoupon::STATUS_AVAILABLE,
                    ]);
                }

                $itemTypeLabel = $lockedPlan->type === 'coupon' ? 'coupon' : 'membership card';
                ActivityLogger::logStrict(
                    'membership.giveaway',
                    "Membership {$itemTypeLabel} plan #{$lockedPlan->id} was given to customer #{$recipientId}.",
                    actor: $lockedActor,
                    subject: $recipient,
                    properties: [
                        'membership_plan_id' => $lockedPlan->id,
                        'batch_id' => $batch->id,
                        'giveaway_id' => $giveaway->id,
                        ...($membership ? ['membership_id' => $membership->id] : ['customer_coupon_id' => $customerCoupon->id]),
                        'expires_at' => $payload['expires_at'],
                        'outcome' => 'given',
                    ],
                );

                $mailRecipients[] = [
                    'user_id' => $recipientId,
                    'email' => $recipient->email,
                    'name' => $recipient->name,
                    'membership_id' => $membership?->id,
                    'customer_coupon_id' => $customerCoupon?->id,
                    'giveaway_id' => $giveaway->id,
                    'plan_type' => $lockedPlan->type,
                ];
                $givenCount++;
            }

            $skippedCount = count($payload['entries']) - $givenCount;
            $batch->update([
                'given_count' => $givenCount,
                'skipped_count' => $skippedCount,
            ]);

            ActivityLogger::logStrict(
                'membership.giveaway_batch',
                "Membership giveaway batch #{$batch->id} completed: {$givenCount} given, {$skippedCount} skipped.",
                actor: $lockedActor,
                subject: $batch,
                properties: [
                    'membership_plan_id' => $lockedPlan->id,
                    'batch_id' => $batch->id,
                    'recipient_mode' => $payload['mode'],
                    'requested_count' => count($payload['entries']),
                    'given_count' => $givenCount,
                    'skipped_count' => $skippedCount,
                    'skip_reasons' => $skipCounts,
                    'expires_at' => $payload['expires_at'],
                ],
            );

            return [
                'idempotent' => false,
                'batch_id' => $batch->id,
                'given' => $givenCount,
                'skipped' => $skippedCount,
                'skip_reasons' => $skipCounts,
                'mail_recipients' => $mailRecipients,
                'plan_name' => $lockedPlan->name,
                'plan_type' => $lockedPlan->type,
                'expires_at' => $payload['expires_at'],
            ];
        });

        if ($result['idempotent']) {
            return $result;
        }

        foreach ($result['mail_recipients'] as $recipient) {
            $itemLabel = $result['plan_type'] === 'coupon' ? 'coupon' : 'membership card';
            $validity = $result['expires_at'] === null
                ? 'with no expiry'
                : 'valid through '.CarbonImmutable::parse($result['expires_at'], self::TIMEZONE)->format('M j, Y');
            $body = sprintf(
                'You received the %s %s, %s. View it in My membership.',
                $result['plan_name'],
                $itemLabel,
                $validity,
            );

            try {
                NotificationService::notify(
                    $recipient['user_id'],
                    Notification::TYPE_MEMBERSHIP_GIVEAWAY,
                    $result['plan_type'] === 'coupon'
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
                Log::error('Membership card giveaway notification failed.', [
                    'giveaway_id' => $recipient['giveaway_id'],
                    'exception' => $exception::class,
                ]);
            }

            try {
                SendMembershipCardGiveawayEmail::dispatch(
                    $recipient['email'],
                    $recipient['name'],
                    $result['plan_name'],
                    $result['expires_at'],
                    $recipient['giveaway_id'],
                    $result['plan_type'],
                );
            } catch (Throwable $exception) {
                Log::error('Membership card giveaway email dispatch failed.', [
                    'giveaway_id' => $recipient['giveaway_id'],
                    'exception' => $exception::class,
                ]);
            }
        }

        unset($result['mail_recipients'], $result['plan_name'], $result['expires_at']);

        return $result;
    }

    private function emailEntries(array $emails): array
    {
        return app(MembershipGiveawayRecipientResolver::class)->emailEntries($emails);
    }

    private function allCustomerEntries(): array
    {
        return app(MembershipGiveawayRecipientResolver::class)->allCustomerEntries();
    }

    private function decodeToken(string $token): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException $exception) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'This confirmation is invalid. Review the giveaway and try again.',
            ]);
        }

        if (
            ! is_array($payload)
            || array_diff([
                'actor_id',
                'plan_id',
                'mode',
                'entries',
                'start_date',
                'term_expiry',
                'expires_at',
                'plan_fingerprint',
                'idempotency_key',
                'expires_at_timestamp',
            ], array_keys($payload)) !== []
            || ! is_array($payload['entries'] ?? null)
            || count($payload['entries']) > self::MAX_RECIPIENTS
            || (int) $payload['expires_at_timestamp'] < now()->timestamp
        ) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'This confirmation has expired. Review the giveaway and try again.',
            ]);
        }

        return $payload;
    }

    private function assertTokenBinding(array $payload, User $actor, MembershipPlan $plan): void
    {
        if (
            (int) $payload['actor_id'] !== (int) $actor->user_id
            || (int) $payload['plan_id'] !== (int) $plan->id
            || ($payload['plan_type'] ?? null) !== $plan->type
            || ! in_array($payload['mode'], ['selected', 'all'], true)
            || ! Str::isUuid((string) $payload['idempotency_key'])
        ) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'This confirmation does not match the selected plan or recipients.',
            ]);
        }
    }

    private function assertTokenPlanTerms(array $payload, MembershipPlan $plan): void
    {
        app(MembershipGiveawayPlanRules::class)->assertTokenTerms($payload, $plan);
    }

    private function assertGiveawayPlan(MembershipPlan $plan): void
    {
        app(MembershipGiveawayPlanRules::class)->assertEligible($plan);
    }

    private function assertCouponExpiryColumnNullable(): void
    {
        app(MembershipGiveawayPlanRules::class)->assertCouponExpiryColumnNullable();
    }

    private function termExpiry(MembershipPlan $plan, CarbonImmutable $startDate): CarbonImmutable
    {
        return app(MembershipGiveawayPlanRules::class)->termExpiry($plan, $startDate);
    }

    private function planFingerprint(MembershipPlan $plan): string
    {
        return app(MembershipGiveawayPlanRules::class)->fingerprint($plan);
    }

    private function incrementReason(array &$counts, string $reason): void
    {
        $counts[$reason] = ($counts[$reason] ?? 0) + 1;
    }

    private function existingResult(MembershipGiveawayBatch $batch): array
    {
        $summary = ActivityLog::query()
            ->where('action', 'membership.giveaway_batch')
            ->where('subject_id', (string) $batch->id)
            ->latest('id')
            ->first();
        $properties = $summary?->properties ?? [];

        return [
            'idempotent' => true,
            'batch_id' => $batch->id,
            'given' => (int) $batch->given_count,
            'skipped' => (int) $batch->skipped_count,
            'skip_reasons' => $properties['skip_reasons'] ?? [],
        ];
    }
}
