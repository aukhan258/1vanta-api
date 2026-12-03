<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteTeamMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WebsiteTeamMemberController extends Controller
{
    public function index(Request $request, Website $website): JsonResponse
    {
        $this->authorizeTeamAccess($request, $website);

        $teamMembers = WebsiteTeamMember::query()
            ->forWebsite($website->id)
            ->with('user:id,firstname,lastname,email,role_id')
            ->latest()
            ->get(['id', 'website_id', 'user_id', 'role', 'permissions', 'can_create_websites', 'is_primary', 'created_at', 'updated_at']);

        return response()->json(['team_members' => $teamMembers]);
    }

    public function store(Request $request, Website $website): JsonResponse
    {
        $this->authorizeTeamAccess($request, $website);

        $attributes = $request->validate([
            'email' => ['required', 'email', 'exists:users,email'],
            'role' => ['nullable', 'string', 'max:50', Rule::in(['owner', 'admin', 'member', 'editor', 'viewer'])],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'max:50'],
            'can_create_websites' => ['nullable', 'boolean'],
            'is_primary' => ['nullable', 'boolean'],
        ]);

        $user = User::query()->where('email', $attributes['email'])->first();

        // Prevent assigning the website's admin as a team member (they already own it)
        if ($user->id === $website->admin_id) {
            return response()->json(['message' => 'The website admin is already the owner of this website.'], 422);
        }

        // Prevent duplicate assignment
        if (WebsiteTeamMember::query()
            ->where('website_id', $website->id)
            ->where('user_id', $user->id)
            ->exists()) {
            return response()->json(['message' => 'User is already assigned to this website.'], 422);
        }

        DB::transaction(function () use ($website, $user, $attributes) {
            WebsiteTeamMember::query()->create([
                'website_id' => $website->id,
                'user_id' => $user->id,
                'role' => $attributes['role'] ?? 'member',
                'permissions' => $attributes['permissions'] ?? null,
                'can_create_websites' => $attributes['can_create_websites'] ?? false,
                'is_primary' => $attributes['is_primary'] ?? false,
            ]);
        });

        $teamMember = WebsiteTeamMember::query()
            ->where('website_id', $website->id)
            ->where('user_id', $user->id)
            ->with('user:id,firstname,lastname,email,role_id')
            ->first();

        return response()->json(['team_member' => $teamMember], 201);
    }

    public function update(Request $request, Website $website, WebsiteTeamMember $teamMember): JsonResponse
    {
        $this->authorizeTeamAccess($request, $website);

        // Ensure the team member belongs to this website
        if ($teamMember->website_id !== $website->id) {
            return response()->json(['message' => 'Team member not found for this website.'], 404);
        }

        $attributes = $request->validate([
            'role' => ['nullable', 'string', 'max:50', Rule::in(['owner', 'admin', 'member', 'editor', 'viewer'])],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'max:50'],
            'can_create_websites' => ['nullable', 'boolean'],
            'is_primary' => ['nullable', 'boolean'],
        ]);

        $teamMember->update(array_filter($attributes, fn ($v) => $v !== null));

        return response()->json(['team_member' => $teamMember->fresh()]);
    }

    public function destroy(Request $request, Website $website, WebsiteTeamMember $teamMember): JsonResponse
    {
        $this->authorizeTeamAccess($request, $website);

        if ($teamMember->website_id !== $website->id) {
            return response()->json(['message' => 'Team member not found for this website.'], 404);
        }

        $teamMember->delete();

        return response()->json(['message' => 'Team member removed successfully.']);
    }

    private function authorizeTeamAccess(Request $request, Website $website): void
    {
        if (Gate::allows('manageTeamMembers', $website)) {
            return;
        }

        abort(403, 'You are not authorized to manage team members for this website.');
    }
}
