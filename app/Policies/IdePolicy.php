<?php

namespace App\Policies;

use App\Models\Akun\User;
use App\Models\Episode\Ide;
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
