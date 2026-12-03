<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteTeamMember;

class WebsitePolicy
{
    private const SYSTEM_OWNER_ROLE_ID = 1;

    private const ADMIN_ROLE_ID = 2;

    /**
     * Determine whether the user can view any models (platform-wide).
     */
    public function viewAny(User $user): bool
    {
        return $user->role_id === self::SYSTEM_OWNER_ROLE_ID;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Website $website): bool
    {
        // System Owner can view any website (read-only)
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return true;
        }

        // Admin who owns the website can view it
        if ($user->role_id === self::ADMIN_ROLE_ID && $website->admin_id === $user->id) {
            return true;
        }

        // Team member assigned to the website can view it
        return WebsiteTeamMember::query()
            ->where('website_id', $website->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        // Only Admins and System Owners can create websites by default
        return in_array($user->role_id, [self::SYSTEM_OWNER_ROLE_ID, self::ADMIN_ROLE_ID], true);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Website $website): bool
    {
        // System Owner manages platform-level settings, not individual Admin websites
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return false;
        }

        // Only the Admin who owns the website can update it
        return $user->role_id === self::ADMIN_ROLE_ID && $website->admin_id === $user->id;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Website $website): bool
    {
        // System Owner does not delete individual Admin websites
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return false;
        }

        return $user->role_id === self::ADMIN_ROLE_ID && $website->admin_id === $user->id;
    }

    /**
     * Determine whether the user can manage team members of the given website.
     */
    public function manageTeamMembers(User $user, Website $website): bool
    {
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return false;
        }

        if ($user->role_id === self::ADMIN_ROLE_ID && $website->admin_id === $user->id) {
            return true;
        }

        $membership = WebsiteTeamMember::query()
            ->where('website_id', $website->id)
            ->where('user_id', $user->id)
            ->first();

        return $membership !== null && $membership->hasPermission('team:manage');
    }

    /**
     * Determine whether the user can manage media for the given website.
     */
    public function manageMedia(User $user, Website $website): bool
    {
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return false;
        }

        if ($user->role_id === self::ADMIN_ROLE_ID && $website->admin_id === $user->id) {
            return true;
        }

        $membership = WebsiteTeamMember::query()
            ->where('website_id', $website->id)
            ->where('user_id', $user->id)
            ->first();

        return $membership !== null && (
            $membership->hasPermission('media:manage') ||
            $membership->hasPermission('pages:edit')
        );
    }

    /**
     * Determine whether the user can view team member counts (platform-level).
     */
    public function viewTeamCounts(User $user): bool
    {
        return $user->role_id === self::SYSTEM_OWNER_ROLE_ID;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Website $website): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Website $website): bool
    {
        return false;
    }
}
