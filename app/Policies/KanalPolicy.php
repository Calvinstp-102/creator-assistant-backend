<?php

namespace App\Policies;

use App\Models\Kanal;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class KanalPolicy
{
    public function delete(User $user, Kanal $kanal): Response
    {
        return $kanal->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
