<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdatePasswordRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class ProfileController extends Controller
{
    /**
     * Data diri + profil tunggal.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->load(['profile.city']);

        return response()->json([
            'data' => (new UserResource($user))->toArray($request),
        ]);
    }

    /**
     * Perbarui data diri dan profil tunggal.
     */
    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();

        if (isset($data['name'])) {
            $user->name = $data['name'];
        }

        if (isset($data['username'])) {
            $user->username = $data['username'];
        }

        if (isset($data['email'])) {
            $user->email = $data['email'];
        }

        if (array_key_exists('phone', $data)) {
            $user->phone = $data['phone'];
        }

        $user->save();

        if (isset($data['profile'])) {
            $profile = $user->profile()->firstOrNew();
            $profile->user_id = $user->id;

            $profileData = $data['profile'];

            if (isset($profileData['headline'])) {
                $profile->headline = $profileData['headline'];
            }
            if (array_key_exists('bio', $profileData)) {
                $profile->bio = $profileData['bio'];
            }
            if (array_key_exists('city_id', $profileData)) {
                $profile->city_id = $profileData['city_id'];
            }
            if (isset($profileData['skills']) && is_array($profileData['skills'])) {
                $profile->skills = array_values(array_filter($profileData['skills']));
            }
            if (array_key_exists('company_name', $profileData)) {
                $profile->company_name = $profileData['company_name'];
            }
            if (array_key_exists('company_description', $profileData)) {
                $profile->company_description = $profileData['company_description'];
            }
            if (array_key_exists('company_website', $profileData)) {
                $profile->company_website = $profileData['company_website'];
            }
            if (array_key_exists('company_logo_path', $profileData)) {
                $profile->company_logo_path = $profileData['company_logo_path'];
            }

            if (! $profile->exists) {
                $profile->completed_jobs_count = 0;
                $profile->rating_avg = 0.00;
                $profile->rating_count = 0;
                $profile->is_active = true;
            }

            $profile->save();
        }

        $user->load(['profile.city']);

        return response()->json([
            'message' => 'Profil berhasil diperbarui.',
            'data' => (new UserResource($user))->toArray($request),
        ]);
    }

    /**
     * Ganti password dengan verifikasi password lama.
     */
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        $user->password = Hash::make($request->validated('password'));
        $user->save();

        $user->tokens()->where('id', '!=', $user->currentAccessToken()?->id)->delete();

        return response()->json(['message' => 'Password berhasil diperbarui.']);
    }

    /**
     * Profil publik berdasarkan username.
     */
    public function publicProfile(Request $request, string $username): JsonResponse
    {
        $user = User::where('username', $username)
            ->where('is_active', true)
            ->with(['profile.city'])
            ->firstOrFail();

        return response()->json([
            'data' => (new UserResource($user))->toArray($request),
        ]);
    }
}
}
