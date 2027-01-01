<?php

namespace App\Policies;

use App\Models\Akun\User;
use App\Models\Rencana\KalenderItem;
use Illuminate\Auth\Access\Response;

class KalenderItemPolicy
{
    public function view(User $user, KalenderItem $item): Response
    {
        return (int) $item->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, KalenderItem $item): Response
    {
        return $this->view($user, $item);
    }

    public function delete(User $user, KalenderItem $item): Response
    {
        return $this->update($user, $item);
    }
}
