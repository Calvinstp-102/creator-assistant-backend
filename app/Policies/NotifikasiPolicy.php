<?php

namespace App\Policies;

use App\Models\Akun\User;
use App\Models\Laporan\Notifikasi;
use Illuminate\Auth\Access\Response;

class NotifikasiPolicy
{
    public function update(User $user, Notifikasi $notifikasi): Response
    {
        return $notifikasi->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
