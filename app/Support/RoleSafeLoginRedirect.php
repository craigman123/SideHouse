<?php

namespace App\Support;

use App\Http\Middleware\SelectRoleGuard;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class RoleSafeLoginRedirect
{
    public const NOTICE = 'You were signed in as another account. It has been replaced.';

    public function captureIntended(Request $request, User $user): ?string
    {
        $intended = $request->session()->pull('url.intended');
        if (! is_string($intended) || $intended === '') {
            return null;
        }

        $path = $this->localPath($request, $intended);
        if ($path === null) {
            return null;
        }

        try {
            $route = Route::getRoutes()->match(Request::create($path, 'GET'));
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return null;
        }

        if ($this->isAuthRoute($route)) {
            return null;
        }

        $requiredGuard = app(SelectRoleGuard::class)->guardForRoute($route);
        if ($requiredGuard === null) {
            $middleware = array_map(
                static fn (string $name): string => explode(':', $name, 2)[0],
                $route->gatherMiddleware(),
            );

            return in_array('auth', $middleware, true) ? null : $path;
        }

        $userGuard = $user->role === 'user' ? 'customer' : $user->role;
        if ($requiredGuard === $userGuard) {
            return $path;
        }

        if (
            $user->role === 'owner'
            && $requiredGuard === 'admin'
            && in_array('owner.page.redirect', array_map(
                static fn (string $name): string => explode(':', $name, 2)[0],
                $route->gatherMiddleware(),
            ), true)
        ) {
            return $path;
        }

        return null;
    }

    public function rememberIntended(Request $request, string $guard, ?string $path): void
    {
        $key = GuardSessionState::key('post_login_redirect', $guard);

        if ($path === null) {
            $request->session()->forget($key);

            return;
        }

        $request->session()->put($key, $path);
    }

    public function destination(Request $request, User $user, string $guard): string
    {
        $path = $request->session()->pull(GuardSessionState::key('post_login_redirect', $guard));

        return is_string($path)
            && str_starts_with($path, '/')
            && ! str_starts_with($path, '//')
            && ! str_contains($path, '\\')
            ? $path
            : $this->homePath($user);
    }

    public function homePath(User $user): string
    {
        return match ($user->role) {
            'owner' => route('owner.dashboard', absolute: false),
            'admin' => route('admin.dashboard', absolute: false),
            'staff' => route('staff.dashboard', absolute: false),
            default => route('user.dashboard', absolute: false),
        };
    }

    public function markReplacement(Request $request, string $guard, bool $replaced): void
    {
        $key = GuardSessionState::key('login_replaced_notice_pending', $guard);
        $request->session()->forget($key);

        if ($replaced) {
            $request->session()->put($key, true);
        }
    }

    public function flashReplacementNotice(Request $request, string $guard): void
    {
        if ($request->session()->pull(GuardSessionState::key('login_replaced_notice_pending', $guard))) {
            $request->session()->flash('account_replaced_notice', self::NOTICE);
        }
    }

    private function localPath(Request $request, string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        if (isset($parts['host'])) {
            if (strcasecmp($parts['host'], $request->getHost()) !== 0) {
                return null;
            }

            if (isset($parts['port']) && (int) $parts['port'] !== $request->getPort()) {
                return null;
            }
        }

        if (isset($parts['scheme']) && ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            return null;
        }

        return $path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function isAuthRoute(RoutingRoute $route): bool
    {
        $name = $route->getName() ?? '';

        return $name === 'login'
            || $name === 'login.submit'
            || $name === 'auth.google'
            || $name === 'register'
            || $name === 'register.submit'
            || $name === 'logout'
            || str_starts_with($name, 'mfa.')
            || str_ends_with($name, '.login')
            || str_ends_with($name, '.logout')
            || str_contains($name, '.mfa.');
    }
}
