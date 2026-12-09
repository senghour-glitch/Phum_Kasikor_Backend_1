<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OpenAIResponsesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class AIChatController extends Controller
{
    public function chat(Request $request, OpenAIResponsesService $ai): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:4000'],
            'history' => ['sometimes', 'array', 'max:20'],
            'history.*.role' => ['required', 'string', 'in:user,assistant'],
            'history.*.text' => ['required', 'string', 'max:2000'],
        ]);

        try {
            return response()->json([
                'success' => true,
                'message' => $ai->chat($data['message'], $data['history'] ?? []),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'message' => 'The agriculture assistant is temporarily unavailable. Please try again.',
            ], 503);
        }
    }
}
