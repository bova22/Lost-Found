<?php

namespace App\Http\Controllers;

use App\Enums\ResponseStatus;
use App\Models\Item;
use App\Models\ItemResponse;
use App\Services\CatalogService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class InboxController extends Controller
{
    public function unread(Request $request): Response
    {
        return response((string) ItemResponse::unreadFor($request->user()))
            ->header('Content-Type', 'text/plain; charset=UTF-8')
            ->header('Cache-Control', 'private, no-store');
    }

    public function __invoke(Request $request): Response
    {
        $direction = $request->query('direction', 'incoming');
        $rawStatus = $request->query('status');
        $status = is_string($rawStatus) ? ResponseStatus::tryFrom($rawStatus) : null;
        abort_unless(in_array($direction, ['incoming', 'outgoing'], true), 404);
        abort_if($request->filled('status') && ! $status, 404);

        $outgoing = $direction === 'outgoing';
        $user = $request->user();
        $mailbox = ItemResponse::mailbox($user, $outgoing);
        $filter = null;
        $itemId = null;
        if ($request->filled('item')) {
            $itemId = filter_var($request->query('item'), FILTER_VALIDATE_INT);
            abort_unless($itemId > 0, 404);
            $mailbox->where('item_id', $itemId);
            $target = Item::find($itemId);
            if ($target && Gate::allows('view', $target) && ($outgoing || $target->user_id === $user->id)) {
                $filter = $target;
            } else {
                // A participant can still read their own message, never the unavailable listing.
                abort_unless($mailbox->exists(), 404);
            }
        }

        $scope = array_filter(['direction' => $direction, 'item' => $itemId]);
        $responses = $mailbox
            ->when($status, fn ($query) => $query->where('status', $status))
            ->with(['item.photos', 'responder:id,name'])
            ->latest('created_at')->latest('id')
            ->paginate(CatalogService::PER_PAGE, ['*'], 'page', max(1, min(1000000, $request->integer('page', 1))))
            ->appends($scope + ['status' => $status?->value]);

        return response()->view('responses', compact('responses', 'scope', 'filter', 'status', 'outgoing'))
            ->header('Cache-Control', 'private, no-store');
    }
}
