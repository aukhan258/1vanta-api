<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WebsiteTeamMember;
use Illuminate\Auth\Access\Response;

class WebsiteTeamMemberPolicy
{
    private const SYSTEM_OWNER_ROLE_ID = 1;
    private const ADMIN_ROLE_ID = 2;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role_id, [self::SYSTEM_OWNER_ROLE_ID, self::ADMIN_ROLE_ID], true);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, WebsiteTeamMember $websiteTeamMember): bool
    {
        // System Owner can view any team membership
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return true;
        }

        // Admin who owns the website can view its team members
        if ($user->role_id === self::ADMIN_ROLE_ID && $websiteTeamMember->website->admin_id === $user->id) {
            return true;
        }

        // Users can view their own memberships
        return $websiteTeamMember->user_id === $user->id;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return in_array($user->role_id, [self::SYSTEM_OWNER_ROLE_ID, self::ADMIN_ROLE_ID], true);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, WebsiteTeamMember $websiteTeamMember): bool
    {
        // System Owner does not manage individual Admin teams
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return false;
        }

        // Admin who owns the website can update its team members
        if ($user->role_id === self::ADMIN_ROLE_ID && $websiteTeamMember->website->admin_id === $user->id) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, WebsiteTeamMember $websiteTeamMember): bool
    {
        // System Owner does not manage individual Admin teams
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return false;
        }

        // Admin who owns the website can remove its team members
        if ($user->role_id === self::ADMIN_ROLE_ID && $websiteTeamMember->website->admin_id === $user->id) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, WebsiteTeamMember $websiteTeamMember): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, WebsiteTeamMember $websiteTeamMember): bool
    {
        return false;
    }
}
