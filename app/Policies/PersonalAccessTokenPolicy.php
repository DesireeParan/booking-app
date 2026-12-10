<?php

namespace App\Policies;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

class PersonalAccessTokenPolicy
{
    /**
     * A token may be revoked only by the member it was issued to.
     *
     * Staff get no exception: a token is a credential, and nobody revokes
     * someone else's through this page.
     */
    public function delete(User $user, PersonalAccessToken $token): bool
    {
        return $token->tokenable_type === $user->getMorphClass()
            && (int) $token->tokenable_id === $user->getKey();
    }
}
