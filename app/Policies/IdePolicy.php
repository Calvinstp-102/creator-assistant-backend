<?php

namespace App\Policies;

use App\Models\Ide;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class IdePolicy
{
    public function update(User $user, Ide $ide): Response
    {
        return (int) $ide->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }

    public function delete(User $user, Ide $ide): Response
    {
        return $this->update($user, $ide);
    }
}
