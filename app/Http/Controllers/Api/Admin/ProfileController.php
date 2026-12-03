<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProfileRequest;
use App\Models\Profile;
use App\Services\SupabaseStorageService;
use Illuminate\Http\JsonResponse;

class ProfileController extends Controller
{
    /**
     * Display the primary profile settings.
     */
    public function show(): JsonResponse
    {
        $profile = Profile::first();

        return response()->json([
            'success' => true,
            'data' => $profile,
        ]);
    }

    /**
     * Update or create the primary profile settings.
     */
    public function update(ProfileRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $profile = Profile::first();

        // Handle avatar / portrait upload if file provided
        $avatarFile = $request->file('avatar')
            ?? $request->file('avatar_url')
            ?? $request->file('portrait')
            ?? $request->file('portrait_url')
            ?? $request->file('image');
        if ($avatarFile) {
            $newAvatar = SupabaseStorageService::upload($avatarFile, 'profiles');
            $validated['avatar_url'] = $newAvatar;
            $validated['avatar'] = $newAvatar;
        } elseif (! empty($validated['avatar_url'])) {
            $validated['avatar'] = $validated['avatar_url'];
        } else {
            unset($validated['avatar_url'], $validated['avatar']);
        }

        // Handle CV upload if file provided
        $cvFile = $request->file('cv') ?? $request->file('cv_url') ?? $request->file('resume');
        if ($cvFile) {
            $newCv = SupabaseStorageService::upload($cvFile, 'profiles');
            $validated['cv_url'] = $newCv;
            $validated['cv'] = $newCv;
        } elseif (! empty($validated['cv_url'])) {
            $validated['cv'] = $validated['cv_url'];
        } else {
            unset($validated['cv_url'], $validated['cv']);
        }

        if ($profile) {
            $oldAvatar = $profile->getRawOriginal('avatar_url') ?? $profile->avatar_url;
            $oldCv = $profile->getRawOriginal('cv_url') ?? $profile->cv_url;

            if (! empty($validated['avatar_url']) && ! empty($oldAvatar) && $validated['avatar_url'] !== $oldAvatar) {
                MediaUploadController::deleteFileSafely($oldAvatar);
            }
            if (! empty($validated['cv_url']) && ! empty($oldCv) && $validated['cv_url'] !== $oldCv) {
                MediaUploadController::deleteFileSafely($oldCv);
            }
            $profile->update($validated);
        } else {
            $profile = Profile::create($validated);
        }

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'data' => $profile->fresh(),
        ]);
    }
}
