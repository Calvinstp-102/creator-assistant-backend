<?php

namespace App\Policies;

use App\Models\RencanaMingguan;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class RencanaMingguanPolicy
{
    public function update(User $user, RencanaMingguan $rencana): Response
    {
        return $rencana->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
