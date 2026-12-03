<?php

namespace App\Http\Middleware;

use App\Services\SystemIntegrityOnlineUsers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class TrackSystemIntegrityOnlineUsers
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $user = $request->user();
            if ($user) {
                app(SystemIntegrityOnlineUsers::class)->record($user);
            }
        } catch (Throwable $exception) {
            Log::warning('System integrity online-user request tracking failed', [
                'exception' => $exception::class,
            ]);

            // Activity tracking must never affect the response.
        }

        return $response;
    }
}
