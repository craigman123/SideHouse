<?php

namespace App\Services;

use App\Jobs\SendMembershipCardGiveawayEmail;
use App\Models\ActivityLog;
use App\Models\CardPurchase;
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
        $this->assertCardPlan($plan);

        if (! in_array($mode, ['selected', 'all'], true)) {
            throw ValidationException::withMessages(['mode' => 'Choose customers by email or all customers.']);
        }

        $startDate = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $termExpiry = $this->termExpiry($plan, $startDate);
        $expiresAt = $requestedExpiry
            ? CarbonImmutable::createFromFormat('!Y-m-d', $requestedExpiry, self::TIMEZONE)
            : $termExpiry;

        if (! $expiresAt || $expiresAt->lt($startDate)) {
            throw ValidationException::withMessages(['expires_at' => 'The expiry date must be today or later.']);
        }

        if ($expiresAt->gt($termExpiry)) {
            throw ValidationException::withMessages([
                'expires_at' => 'A gifted card cannot expire after the card plan term.',
            ]);
        }

        $entries = $mode === 'all'
            ? $this->allCustomerEntries()
            : $this->emailEntries($emails);

        if (count(array_filter($entries, static fn (array $entry): bool => $entry['user_id'] !== null)) === 0) {
            throw ValidationException::withMessages([
                'recipients' => 'No registered customer accounts were found to receive this card.',
            ]);
        }

        $confirmationId = (string) Str::uuid();
        $payload = [
            'actor_id' => (int) $actor->user_id,
            'plan_id' => (int) $plan->id,
            'mode' => $mode,
            'entries' => $entries,
            'start_date' => $startDate->toDateString(),
            'term_expiry' => $termExpiry->toDateString(),
            'expires_at' => $expiresAt->toDateString(),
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
            'recipient_mode' => $mode,
            'recipient_count' => count($entries),
            'preflight_skipped' => $skipCounts,
            'expires_at' => $expiresAt->toDateString(),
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
            $this->assertCardPlan($lockedPlan);
            $this->assertTokenPlanTerms($payload, $lockedPlan);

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

            $activeCardOwners = $recipientIds === []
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

            $pendingPurchaseOwners = $recipientIds === []
                ? collect()
                : CardPurchase::query()
                    ->whereIn('user_id', $recipientIds)
                    ->where('membership_plan_id', $lockedPlan->id)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->pluck('user_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->unique();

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

                if ($activeCardOwners->contains($recipientId)) {
                    $this->incrementReason($skipCounts, 'already_active_card');
                    continue;
                }

                if ($pendingPurchaseOwners->contains($recipientId)) {
                    $this->incrementReason($skipCounts, 'pending_purchase');
                    continue;
                }

                $membership = Membership::query()->create([
                    'user_id' => $recipientId,
                    'membership_plan_id' => $lockedPlan->id,
                    'start_date' => $payload['start_date'],
                    'expiry_date' => $payload['expires_at'],
                    'status' => 'active',
                ]);

                $giveaway = MembershipGiveaway::query()->create([
                    'batch_id' => $batch->id,
                    'recipient_user_id' => $recipientId,
                    'membership_plan_id' => $lockedPlan->id,
                    'membership_id' => $membership->id,
                    'expires_at' => $payload['expires_at'],
                    'status' => 'active',
                ]);

                ActivityLogger::logStrict(
                    'membership.giveaway',
                    "Membership card plan #{$lockedPlan->id} was given to customer #{$recipientId}.",
                    actor: $lockedActor,
                    subject: $recipient,
                    properties: [
                        'membership_plan_id' => $lockedPlan->id,
                        'batch_id' => $batch->id,
                        'membership_id' => $membership->id,
                        'giveaway_id' => $giveaway->id,
                        'expires_at' => $payload['expires_at'],
                        'outcome' => 'given',
                    ],
                );

                $mailRecipients[] = [
                    'user_id' => $recipientId,
                    'email' => $recipient->email,
                    'name' => $recipient->name,
                    'membership_id' => $membership->id,
                    'giveaway_id' => $giveaway->id,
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
                "Membership card giveaway batch #{$batch->id} completed: {$givenCount} given, {$skippedCount} skipped.",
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
                'expires_at' => $payload['expires_at'],
            ];
        });

        if ($result['idempotent']) {
            return $result;
        }

        foreach ($result['mail_recipients'] as $recipient) {
            $body = sprintf(
                'You received the %s membership card, valid through %s. View it in My membership.',
                $result['plan_name'],
                CarbonImmutable::parse($result['expires_at'], self::TIMEZONE)->format('M j, Y'),
            );

            try {
                NotificationService::notify(
                    $recipient['user_id'],
                    Notification::TYPE_MEMBERSHIP_GIVEAWAY,
                    'You received a membership card',
                    $body,
                    [
                        'membership_id' => $recipient['membership_id'],
                        'membership_giveaway_id' => $recipient['giveaway_id'],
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
        $addresses = collect($emails)
            ->flatMap(static fn ($email): array => preg_split('/[,\\r\\n]+/u', (string) $email, -1, PREG_SPLIT_NO_EMPTY) ?: [])
            ->map(static fn (string $email): string => mb_strtolower(trim($email)))
            ->filter()
            ->unique()
            ->values();

        if ($addresses->isEmpty()) {
            throw ValidationException::withMessages(['emails' => 'Enter at least one customer email address.']);
        }

        if ($addresses->count() > self::MAX_RECIPIENTS) {
            throw ValidationException::withMessages(['emails' => 'Give cards to no more than 100 customers at a time.']);
        }

        return $addresses->map(function (string $email): array {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return ['user_id' => null, 'reason' => 'unknown_email'];
            }

            $matches = User::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->limit(2)
                ->get(['user_id', 'role']);

            if ($matches->isEmpty()) {
                return ['user_id' => null, 'reason' => 'unknown_email'];
            }

            if ($matches->count() > 1) {
                return ['user_id' => null, 'reason' => 'ambiguous_email'];
            }

            $recipient = $matches->first();
            if ($recipient->role !== 'user') {
                return ['user_id' => null, 'reason' => 'not_customer'];
            }

            return ['user_id' => (int) $recipient->user_id, 'reason' => null];
        })->all();
    }

    private function allCustomerEntries(): array
    {
        $userIds = User::query()
            ->where('role', 'user')
            ->orderBy('user_id')
            ->limit(self::MAX_RECIPIENTS + 1)
            ->pluck('user_id');

        if ($userIds->count() > self::MAX_RECIPIENTS) {
            throw ValidationException::withMessages([
                'recipients' => 'All customers exceeds the 100-recipient limit. Select up to 100 customers by email.',
            ]);
        }

        if ($userIds->isEmpty()) {
            throw ValidationException::withMessages(['recipients' => 'There are no registered customers to receive this card.']);
        }

        return $userIds
            ->map(static fn ($id): array => ['user_id' => (int) $id, 'reason' => null])
            ->all();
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
            || ! isset(
                $payload['actor_id'],
                $payload['plan_id'],
                $payload['mode'],
                $payload['entries'],
                $payload['start_date'],
                $payload['term_expiry'],
                $payload['expires_at'],
                $payload['plan_fingerprint'],
                $payload['idempotency_key'],
                $payload['expires_at_timestamp'],
            )
            || ! is_array($payload['entries'])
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
            || ! in_array($payload['mode'], ['selected', 'all'], true)
            || ! Str::isUuid((string) $payload['idempotency_key'])
        ) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'This confirmation does not match the selected card or recipients.',
            ]);
        }
    }

    private function assertTokenPlanTerms(array $payload, MembershipPlan $plan): void
    {
        $startDate = CarbonImmutable::createFromFormat('!Y-m-d', $payload['start_date'], self::TIMEZONE);
        $termExpiry = $startDate ? $this->termExpiry($plan, $startDate) : null;

        if (
            ! $termExpiry
            || $termExpiry->toDateString() !== $payload['term_expiry']
            || $this->planFingerprint($plan) !== $payload['plan_fingerprint']
            || CarbonImmutable::parse($payload['expires_at'], self::TIMEZONE)->gt($termExpiry)
        ) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'The card plan changed. Review the giveaway and confirm again.',
            ]);
        }
    }

    private function assertCardPlan(MembershipPlan $plan): void
    {
        abort_unless($plan->type === 'card', 404);

        if (
            $plan->expiry_date
            && $plan->expiry_date->toDateString() < CarbonImmutable::now(self::TIMEZONE)->toDateString()
        ) {
            throw ValidationException::withMessages([
                'expires_at' => 'This card plan has already expired and cannot be given.',
            ]);
        }
    }

    private function termExpiry(MembershipPlan $plan, CarbonImmutable $startDate): CarbonImmutable
    {
        $expiry = $plan->expiry_date
            ? CarbonImmutable::parse($plan->expiry_date->toDateString(), self::TIMEZONE)
            : $startDate->addDays(max(0, (int) $plan->duration_days));

        if ($expiry->lt($startDate)) {
            throw ValidationException::withMessages([
                'expires_at' => 'This card plan has already expired and cannot be given.',
            ]);
        }

        return $expiry;
    }

    private function planFingerprint(MembershipPlan $plan): string
    {
        return hash('sha256', json_encode([
            'id' => (int) $plan->id,
            'name' => $plan->name,
            'description' => $plan->description,
            'price' => (string) $plan->price,
            'discount_type' => $plan->discount_type,
            'discount_value' => (string) $plan->discount_value,
            'discount_percent' => (int) $plan->discount_percent,
            'players' => (int) $plan->players,
            'duration_days' => (int) $plan->duration_days,
            'expiry_date' => $plan->expiry_date?->toDateString(),
            'status' => $plan->status,
            'type' => $plan->type,
        ], JSON_THROW_ON_ERROR));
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
