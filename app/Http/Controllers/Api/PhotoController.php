<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ItemPhoto;
use App\Services\PhotoService;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PhotoController extends Controller
{
    public function __construct(private readonly PhotoService $photos) {}

    public function show(ItemPhoto $photo): StreamedResponse
    {
        // Never cache visibility or trust a previously issued photo URL. The
        // relationship includes trashed parents so those explicitly become 404.
        $item = $photo->item()->first();

        if (! $item || $item->trashed() || Gate::denies('view', $item)) {
            abort(404);
        }

        return $this->photos->response($photo);
    }
}
