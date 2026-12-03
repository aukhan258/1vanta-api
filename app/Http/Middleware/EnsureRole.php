<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    private const SYSTEM_OWNER_ROLE_ID = 1;
    private const ADMIN_ROLE_ID = 2;
    private const MEMBER_ROLE_ID = 3;

    /**
     * Handle an incoming request.
     *
     * @param  array<int>  ...$allowedRoles
     */
    public function handle(Request $request, Closure $next, ...$allowedRoles): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $roleIds = array_map(fn ($role) => match (strtolower($role)) {
            'system_owner', 'owner' => self::SYSTEM_OWNER_ROLE_ID,
            'admin', 'administrator' => self::ADMIN_ROLE_ID,
            'member', 'team_member' => self::MEMBER_ROLE_ID,
            default => null,
        }, $allowedRoles);

        $roleIds = array_filter($roleIds, fn ($id) => $id !== null);

        if (empty($roleIds) || !in_array((int) $user->role_id, $roleIds, true)) {
            return response()->json(['message' => 'You do not have the required role to access this resource.'], 403);
        }

        return $next($request);
    }
}
