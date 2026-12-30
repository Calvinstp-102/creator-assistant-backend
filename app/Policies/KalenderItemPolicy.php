<?php

namespace App\Policies;

use App\Models\KalenderItem;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class KalenderItemPolicy
{
    public function update(User $user, KalenderItem $item): Response
    {
        return (int) $item->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }

    public function delete(User $user, KalenderItem $item): Response
    {
        return $this->update($user, $item);
    }
}
