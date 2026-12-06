<?php

namespace App\Support;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Who sees and reaches the API tokens page (R-81, owner decision 6): tokens are a developer tool, so they are for
 * the people who run the team, not a menu item for everyone. A person who already holds a token keeps the page so
 * they can always revoke it.
 */
final class ApiTokenAccess
{
    public static function allows(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        $team = $user->currentTeam;

        if ($team !== null && ($user->ownsTeam($team) || $user->hasRole('admin'))) {
            return true;
        }

        return PersonalAccessToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->exists();
    }
}
