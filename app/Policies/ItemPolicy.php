<?php

namespace App\Policies;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\User;

class ItemPolicy
{
    public function viewAny(?User $user = null): bool
    {
        return true;
    }

    public function view(?User $user, Item $item): bool
    {
        if ($item->trashed()) {
            return false;
        }

        return $item->status === ItemStatus::Published
            || ($user !== null && ($this->owns($user, $item) || $user->isModerator()));
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Item $item): bool
    {
        return ! $item->trashed() && ($this->owns($user, $item) || $user->isAdmin());
    }

    public function delete(User $user, Item $item): bool
    {
        return ! $item->trashed() && ($this->owns($user, $item) || $user->isAdmin());
    }

    public function close(User $user, Item $item): bool
    {
        return ! $item->trashed() && $this->owns($user, $item)
            && in_array($item->status, [ItemStatus::Draft, ItemStatus::Published], true);
    }

    public function viewMatches(User $user, Item $item): bool
    {
        return ! $item->trashed() && $this->owns($user, $item);
    }

    public function revealContact(User $user, Item $item): bool
    {
        return ! $item->trashed() && $item->status === ItemStatus::Published && ! $this->owns($user, $item);
    }

    public function moderate(User $user, Item $item): bool
    {
        return ! $item->trashed() && $user->isModerator();
    }

    private function owns(User $user, Item $item): bool
    {
        return (int) $user->getKey() === (int) $item->user_id;
    }
}
