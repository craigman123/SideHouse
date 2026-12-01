<?php

namespace App\Services;

use App\Models\MembershipProfile;
use App\Models\MembershipSkillLevelHistory;
use App\Models\OpenPlayResult;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MembershipSkillLevelService
{
    public function changeLevel(
        MembershipProfile $profile,
        string $toLevel,
        string $reason,
        User $actor,
    ): MembershipProfile {
        $role = app(OpenPlayResultAuthorization::class)->assertCanWrite($actor);
        if (! in_array($role, config('membership.skill_level_change_roles', []), true)) {
            throw new AuthorizationException('This role cannot change skill levels.');
        }
        $this->validateLevel($toLevel);
        $reason = $this->validateReason($reason);
        $levels = array_keys(config('membership.skill_levels', []));

        return DB::transaction(function () use ($profile, $toLevel, $reason, $actor, $role, $levels) {
            $locked = MembershipProfile::query()->lockForUpdate()->findOrFail($profile->getKey());
            $fromLevel = (string) $locked->skill_level;

            if ($fromLevel === $toLevel) {
                return $locked;
            }
            $currentIndex = $this->levelIndex($fromLevel, $levels);
            if (
                $role === 'staff'
                && ($currentIndex < 0 || $this->levelIndex($toLevel, $levels) !== $currentIndex + 1)
            ) {
                throw new AuthorizationException('Staff can raise a skill level by one step at a time.');
            }

            $locked->skill_level = $toLevel;
            $locked->save();
            $this->recordTransition(
                $locked,
                null,
                $actor,
                $fromLevel,
                $toLevel,
                $reason,
                'manual',
                'manual:'.Str::uuid(),
            );

            return $locked->refresh();
        });
    }

    public function recordTransition(
        MembershipProfile $profile,
        ?OpenPlayResult $result,
        User $actor,
        string $fromLevel,
        string $toLevel,
        string $reason,
        string $changeType,
        string $effectKey,
    ): MembershipSkillLevelHistory {
        return MembershipSkillLevelHistory::query()->create([
            'membership_profile_id' => $profile->getKey(),
            'user_id' => $profile->user_id,
            'open_play_result_id' => $result?->getKey(),
            'effect_key' => $effectKey,
            'change_type' => $changeType,
            'level_before' => $fromLevel,
            'level_after' => $toLevel,
            'reason' => $this->validateReason($reason),
            'changed_by_user_id' => $actor->user_id,
        ]);
    }

    public function validateLevel(string $level): void
    {
        if (! array_key_exists($level, config('membership.skill_levels', []))) {
            throw ValidationException::withMessages(['skill_level' => 'Choose a valid skill level.']);
        }
    }

    public function validateReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'A reason of 1 to 500 characters is required.']);
        }

        return $reason;
    }

    private function levelIndex(string $level, array $levels): int
    {
        $index = array_search($level, $levels, true);

        return $index === false ? -1 : $index;
    }
}
