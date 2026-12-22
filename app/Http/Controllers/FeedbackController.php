<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFeedbackRequest;
use App\Models\FeedbackMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

class FeedbackController extends Controller
{
    public function store(StoreFeedbackRequest $request): RedirectResponse
    {
        FeedbackMessage::create($request->validated());

        return to_route('feedback')->with('sent', true);
    }

    public function inbox(): Response
    {
        return response()->view('feedback-inbox', [
            'messages' => FeedbackMessage::latest('id')->paginate(10),
        ])->header('Cache-Control', 'private, no-store');
    }
}
