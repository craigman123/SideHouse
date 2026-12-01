<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

class OpenPlayResultAuthorization
{
    public function assertCanRead(User $actor, ?Request $request = null): string
    {
        return $this->assertRole($actor, false, false, $request);
    }

    public function assertCanWrite(
        User $actor,
        bool $ownerOrAdminOnly = false,
        ?Request $request = null,
    ): string {
        return $this->assertRole($actor, $ownerOrAdminOnly, true, $request);
    }

    private function assertRole(
        User $actor,
        bool $ownerOrAdminOnly,
        bool $write,
        ?Request $request,
    ): string {
        $access = app(UserAccessService::class);
        $realRole = $access->realRole($actor);
        $effectiveRole = $access->effectiveRole($actor, $request);

        if ($write && $realRole === 'admin' && $effectiveRole !== 'admin') {
            throw new AuthorizationException('An admin using Switch access cannot change open-play results.');
        }

        if (! in_array($effectiveRole, ['staff', 'owner', 'admin'], true)) {
            throw new AuthorizationException('Only staff, owners and admins can access open-play results.');
        }

        if ($ownerOrAdminOnly && ! in_array($effectiveRole, ['owner', 'admin'], true)) {
            throw new AuthorizationException('Only an owner or admin can perform this action.');
        }

        if (! $access->allows($actor, 'calendar_events.open_play', $request)) {
            throw new AuthorizationException('You do not have permission to manage open-play results.');
        }

        return $effectiveRole;
    }
}
