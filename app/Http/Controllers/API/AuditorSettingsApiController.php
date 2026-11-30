<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\AuditorSettingsRequest;
use App\Services\Auditor\AuditorService;
use App\Services\Auditor\AuditorSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * The user's auditor settings: Paperless token (write-only, stored encrypted) and mappings.
 * Settings-gated on every action, like the other credential controllers.
 */
#[Middleware('auth:sanctum')]
#[Middleware('verified')]
#[Middleware('abilities:settings', only: ['show', 'update', 'test'])]
class AuditorSettingsApiController extends Controller
{
    public function __construct(
        private readonly AuditorSettingsService $settingsService,
        private readonly AuditorService $auditorService,
    ) {
    }

    /**
     * Get the auditor settings
     *
     * Never returns the Paperless token, only whether one is stored.
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->settingsService->forUser($request->user()));
    }

    /**
     * Save the auditor settings
     *
     * The token is replaced only when a new one is sent, or removed with clear_token.
     */
    public function update(AuditorSettingsRequest $request): JsonResponse
    {
        $user = $request->user();
        $previous = $this->auditorService->clientFor($user);
        $this->settingsService->save($user, $request->validated());

        // Cached Paperless data was read with the old settings.
        if ($previous !== null) {
            $this->auditorService->forgetPaperlessData($previous);
        }

        return response()->json($this->settingsService->forUser($user->fresh()));
    }

    /**
     * Test the Paperless connection
     *
     * Uses the token sent, or the stored one, and lists the storage paths, document types,
     * custom fields and Inbox tags the token can see.
     */
    public function test(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'paperless_token' => ['nullable', 'string', 'max:255'],
            'storage_path_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $token = $validated['paperless_token'] ?? null;
        if ($token === null || $token === '') {
            $token = $request->user()->auditorSetting()->first()?->paperless_token;
        }
        if ($token === null || $token === '') {
            return response()->json(['ok' => false, 'message' => __('Enter a Paperless API token first.')]);
        }

        return response()->json($this->settingsService->test(
            $token,
            isset($validated['storage_path_id']) ? (int) $validated['storage_path_id'] : null,
        ));
    }
}
