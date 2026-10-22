<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdatePasswordRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\EmployerProfile;
use App\Models\User;
use App\Models\WorkerProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class ProfileController extends Controller
{
    /**
     * Data diri + dua sisi profil (pencari kerja & pemberi kerja).
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->load(['workerProfile.city', 'employerProfile.city']);

        return response()->json([
            'data' => (new UserResource($user))->toArray($request),
        ]);
    }

    /**
     * Perbarui data diri dan/atau kedua sisi profil.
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

        if (isset($data['worker'])) {
            $workerProfile = WorkerProfile::firstOrCreate(['user_id' => $user->id]);
            $workerProfile->fill($data['worker']);
            $workerProfile->save();
        }

        if (isset($data['employer'])) {
            $employerProfile = EmployerProfile::firstOrCreate(
                ['user_id' => $user->id],
                ['company_name' => $data['name'] ?? 'Perusahaan Saya'],
            );
            $employerProfile->fill($data['employer']);
            $employerProfile->save();
        }

        $user->load(['workerProfile.city', 'employerProfile.city']);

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
     * Profil publik yang dilihat prospective pemberi kerja atau pekerja.
     */
    public function publicProfile(Request $request, string $username): JsonResponse
    {
        $user = User::where('username', $username)
            ->with(['workerProfile.city', 'employerProfile.city'])
            ->firstOrFail();

        return response()->json([
            'data' => (new UserResource($user))->toArray($request),
        ]);
    }
}
