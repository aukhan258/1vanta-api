<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WebsitePage;
use Illuminate\Auth\Access\Response;

class WebsitePagePolicy
{
    private const SYSTEM_OWNER_ROLE_ID = 1;
    private const ADMIN_ROLE_ID = 2;

    /**
     * Determine whether the user can view any pages.
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role_id, [self::SYSTEM_OWNER_ROLE_ID, self::ADMIN_ROLE_ID], true);
    }

    /**
     * Determine whether the user can view the page.
     */
    public function view(User $user, WebsitePage $page): bool
    {
        // System Owner can view any page (read-only)
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return true;
        }

        // Admin who owns the website can view its pages
        if ($user->role_id === self::ADMIN_ROLE_ID && $page->website->admin_id === $user->id) {
            return true;
        }

        // Team member assigned to the website can view its pages
        return \App\Models\WebsiteTeamMember::query()
            ->where('website_id', $page->website_id)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Determine whether the user can create pages.
     */
    public function create(User $user): bool
    {
        return in_array($user->role_id, [self::SYSTEM_OWNER_ROLE_ID, self::ADMIN_ROLE_ID], true);
    }

    /**
     * Determine whether the user can update the page.
     */
    public function update(User $user, WebsitePage $page): bool
    {
        // System Owner does not modify individual Admin website content
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return false;
        }

        // Admin who owns the website can update its pages
        if ($user->role_id === self::ADMIN_ROLE_ID && $page->website->admin_id === $user->id) {
            return true;
        }

        // Team member with pages:edit permission can update
        $membership = \App\Models\WebsiteTeamMember::query()
            ->where('website_id', $page->website_id)
            ->where('user_id', $user->id)
            ->first();

        return $membership !== null && $membership->hasPermission('pages:edit');
    }

    /**
     * Determine whether the user can delete the page.
     */
    public function delete(User $user, WebsitePage $page): bool
    {
        // System Owner does not delete individual Admin website content
        if ($user->role_id === self::SYSTEM_OWNER_ROLE_ID) {
            return false;
        }

        // Admin who owns the website can delete its pages
        if ($user->role_id === self::ADMIN_ROLE_ID && $page->website->admin_id === $user->id) {
            return true;
        }

        $membership = \App\Models\WebsiteTeamMember::query()
            ->where('website_id', $page->website_id)
            ->where('user_id', $user->id)
            ->first();

        return $membership !== null && $membership->hasPermission('pages:delete');
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, WebsitePage $page): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, WebsitePage $page): bool
    {
        return false;
    }
}
