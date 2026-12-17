<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\SumUpSettingsRequest;
use App\Jobs\ImportSumUpTransactions;
use App\Services\SumUp\SumUpSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * The user's SumUp import settings: API key (write-only, stored encrypted), where sales and fees go,
 * and the category rules. Settings-gated on every action, like the other credential controllers.
 */
#[Middleware('auth:sanctum')]
#[Middleware('verified')]
#[Middleware('abilities:settings', only: ['show', 'update', 'test', 'import'])]
class SumUpSettingsApiController extends Controller
{
    public function __construct(private readonly SumUpSettingsService $settingsService)
    {
    }

    /**
     * Get the SumUp import settings
     *
     * Never returns the API key, only whether one is stored.
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->settingsService->forUser($request->user()));
    }

    /**
     * Save the SumUp import settings
     *
     * The API key is replaced only when a new one is sent, or removed with clear_api_key.
     */
    public function update(SumUpSettingsRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->settingsService->save($user, $request->validated());

        return response()->json($this->settingsService->forUser($user->fresh()));
    }

    /**
     * Test the SumUp connection
     *
     * Uses the API key sent, or the stored one, and checks it belongs to the merchant code.
     */
    public function test(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'api_key' => ['nullable', 'string', 'max:255'],
            'merchant_code' => ['nullable', 'string', 'max:32'],
        ]);

        $apiKey = $validated['api_key'] ?? null;
        if ($apiKey === null || $apiKey === '') {
            $apiKey = $request->user()->sumUpConnection()->first()?->api_key;
        }
        if ($apiKey === null || $apiKey === '') {
            return response()->json(['ok' => false, 'message' => __('Enter a SumUp API key first.')]);
        }

        return response()->json($this->settingsService->test(mb_trim($apiKey), $validated['merchant_code'] ?? null));
    }

    /**
     * Import from SumUp now
     *
     * Queues the import; the result shows on the settings page when it is done.
     */
    public function import(Request $request): JsonResponse
    {
        $connection = $request->user()->sumUpConnection()->first();
        if ($connection === null || ! $connection->enabled || ! $connection->isComplete()) {
            return response()->json(['message' => __('Turn the SumUp import on and save the settings first.')], 422);
        }

        ImportSumUpTransactions::dispatch($connection->id);

        return response()->json(['message' => __('The SumUp import has started. Reload this page in a minute to see the result.')], 202);
    }
}
