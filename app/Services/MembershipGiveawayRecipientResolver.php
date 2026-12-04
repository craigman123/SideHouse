<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Validation\ValidationException;

class MembershipGiveawayRecipientResolver
{
    public const MAX_RECIPIENTS = 100;

    public function emailEntries(array $emails): array
    {
        $addresses = collect($emails)
            ->flatMap(static fn ($email): array => preg_split('/[,\r\n]+/u', (string) $email, -1, PREG_SPLIT_NO_EMPTY) ?: [])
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

    public function allCustomerEntries(): array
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
            throw ValidationException::withMessages(['recipients' => 'There are no registered customers to receive this item.']);
        }

        return $userIds
            ->map(static fn ($id): array => ['user_id' => (int) $id, 'reason' => null])
            ->all();
    }
}
