<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LifeAssistantService;
use Illuminate\Http\Request;

class LifeAssistantController extends Controller
{
    public function __construct(private readonly LifeAssistantService $assistant) {}

    public function summary()
    {
        $briefing = app(DailyBriefingController::class)->data();

        try {
            return $this->successResponse(['summary' => $this->assistant->summarize($briefing)]);
        } catch (\Throwable $e) {
            return $this->aiFailure($e);
        }
    }

    public function quickAdd(Request $r)
    {
        $data = $r->validate(['text' => ['required', 'string', 'min:2', 'max:500']]);

        try {
            return $this->successResponse($this->assistant->parseQuickAdd($data['text'], auth()->id()));
        } catch (\DomainException $e) {
            return $this->errorResponse($e->getMessage(), status: 422);
        } catch (\Throwable $e) {
            return $this->aiFailure($e);
        }
    }

    // Provider/network problems are not the user's fault: log them, return a readable message.
    private function aiFailure(\Throwable $e)
    {
        report($e);
        $reason = $e instanceof \RuntimeException ? $e->getMessage() : 'The service could not be reached.';

        return $this->errorResponse("The AI service is unavailable right now. {$reason} Please try again.", status: 502);
    }
}
