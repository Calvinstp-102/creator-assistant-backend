<?php

namespace App\Policies;

use App\Models\Akun\User;
use App\Models\Tanya\Percakapan;
use Illuminate\Auth\Access\Response;

class PercakapanPolicy
{
    public function view(User $user, Percakapan $percakapan): Response
    {
        return (int) $percakapan->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }

    public function delete(User $user, Percakapan $percakapan): Response
    {
        return $this->view($user, $percakapan);
    }
}
