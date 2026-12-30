<?php

namespace App\Policies;

use App\Models\Notifikasi;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class NotifikasiPolicy
{
    public function update(User $user, Notifikasi $notifikasi): Response
    {
        return $notifikasi->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
