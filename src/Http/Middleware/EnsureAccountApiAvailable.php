<?php

namespace Botble\Api\Http\Middleware;

use Botble\Api\Facades\ApiHelper;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Closes the public account endpoints (register, login, email check, password reset,
 * verification) while no plugin has set a customer model, so the API still points at
 * the admin users table. Runs before validation so no response tells an attacker
 * whether an admin email exists or whether an admin password is right.
 */
class EnsureAccountApiAvailable
{
    public function handle(Request $request, Closure $next)
    {
        if (ApiHelper::isAdminModel()) {
            return response()->json([
                'error' => true,
                'message' => __('This endpoint is not available.'),
                'data' => null,
            ], Response::HTTP_NOT_FOUND);
        }

        return $next($request);
    }
}
