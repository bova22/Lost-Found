<?php

namespace App\Policies;

use App\Models\ItemResponse;
use App\Models\User;

class ItemResponsePolicy
{
    public function view(User $user, ItemResponse $response): bool
    {
        return (int) $user->getKey() === (int) $response->responder_id || $this->update($user, $response);
    }

    public function update(User $user, ItemResponse $response): bool
    {
        return $response->item !== null && (int) $user->getKey() === (int) $response->item->user_id;
    }
}
