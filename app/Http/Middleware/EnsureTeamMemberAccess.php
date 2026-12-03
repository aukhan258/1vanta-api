<?php

namespace App\Http\Middleware;

use App\Models\Website;
use App\Models\WebsiteTeamMember;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTeamMemberAccess
{
    private const SYSTEM_OWNER_ROLE_ID = 1;
    private const ADMIN_ROLE_ID = 2;

    /**
     * Handle an incoming request.
     *
     * The route must have a {website} parameter. The middleware verifies that
     * the authenticated user can access the given website (owner, admin, or
     * assigned team member), preventing cross-tenant access and IDOR.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $websiteId = $request->route('website');

        if (!$websiteId) {
            return response()->json(['message' => 'Website context is required.'], 400);
        }

        $website = Website::query()->find($websiteId);

        if (!$website) {
            return response()->json(['message' => 'Website not found.'], 404);
        }

        // System Owner can view any website (read-only)
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return $next($request);
        }

        // Admin who owns the website can access it
        if ($user->role_id === self::ADMIN_ROLE_ID && $website->admin_id === $user->id) {
            return $next($request);
        }

        // Team member assigned to the website can access it
        $isMember = WebsiteTeamMember::query()
            ->where('website_id', $website->id)
            ->where('user_id', $user->id)
            ->exists();

        if (!$isMember) {
            return response()->json(['message' => 'You are not assigned to this website.'], 403);
        }

        return $next($request);
    }
}
