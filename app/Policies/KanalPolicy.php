<?php

namespace App\Policies;

use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Illuminate\Auth\Access\Response;

class KanalPolicy
{
    public function view(User $user, Kanal $kanal): Response
    {
        return $this->delete($user, $kanal);
    }

    public function delete(User $user, Kanal $kanal): Response
    {
        return $kanal->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
