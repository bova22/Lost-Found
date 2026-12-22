<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\ResponseStatus;
use App\Models\Item;
use App\Models\ItemResponse;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ResponseService
{
    public function create(User $user, Item $item, string $message): ItemResponse
    {
        try {
            return DB::transaction(function () use ($user, $item, $message) {
                $target = Item::query()->lockForUpdate()->findOrFail($item->id);
                abort_unless($target->status === ItemStatus::Published, 404);
                abort_if((int) $target->user_id === (int) $user->id, 403);
                abort_if(ItemResponse::query()->where('item_id', $target->id)->where('responder_id', $user->id)->whereIn('status', ['new', 'viewed', 'accepted'])->exists(), 409);
                $response = new ItemResponse;
                $response->forceFill(['item_id' => $target->id, 'responder_id' => $user->id, 'message' => $message, 'status' => ResponseStatus::New])->save();

                return $response;
            }, 3);
        } catch (QueryException $exception) {
            if ($exception instanceof \Illuminate\Database\UniqueConstraintViolationException) {
                abort(409);
            }
            throw $exception;
        }
    }

    public function update(User $user, ItemResponse $response, string $status): ItemResponse
    {
        return DB::transaction(function () use ($user, $response, $status) {
            $item = Item::query()->lockForUpdate()->findOrFail($response->item_id);
            $response = ItemResponse::query()->lockForUpdate()->findOrFail($response->id);
            $response->setRelation('item', $item);
            Gate::forUser($user)->authorize('update', $response);
            $current = $response->status->value;
            if ($current === $status) {
                return $response;
            }
            $transitions = ['new' => ['viewed', 'accepted', 'rejected'], 'viewed' => ['accepted', 'rejected'], 'accepted' => [], 'rejected' => []];
            abort_unless(in_array($status, $transitions[$current], true), 409);
            $response->forceFill(['status' => ResponseStatus::from($status)])->save();

            return $response;
        }, 3);
    }
}
