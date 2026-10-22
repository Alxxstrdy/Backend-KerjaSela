<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\EmployerProfile;
use App\Models\User;
use App\Models\WorkerProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Daftarkan akun baru. Satu akun dapat memiliki dua sisi sekaligus
     * (pencari kerja & pemberi kerja) lewat payload role.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = User::create([
            'name' => $data['name'],
            'username' => $data['username'],
            'email' => $data['email'],
            'password' => $data['password'],
            'phone' => $data['phone'] ?? null,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        if (($data['role'] ?? null) === 'worker') {
            WorkerProfile::create([
                'user_id' => $user->id,
                'headline' => $data['headline'] ?? null,
                'city_id' => $data['city_id'] ?? null,
                'skills' => [],
            ]);
        }

        if (($data['role'] ?? null) === 'employer') {
            EmployerProfile::create([
                'user_id' => $user->id,
                'company_name' => $data['company_name'],
                'city_id' => $data['city_id'] ?? null,
            ]);
        }

        $user->load(['workerProfile.city', 'employerProfile.city']);

        return response()->json([
            'token' => $user->createToken('api')->plainTextToken,
            'user' => (new UserResource($user))->toArray($request),
        ], 201);
    }

    /**
     * Masuk dan dapatkan token untuk calls berikutnya.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Email atau password salah.'],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => ['Akun ini dinonaktifkan. Hubungi admin.'],
            ]);
        }

        $user->update(['last_login_at' => now()]);
        $user->load(['workerProfile.city', 'employerProfile.city']);

        return response()->json([
            'token' => $user->createToken('api')->plainTextToken,
            'user' => (new UserResource($user))->toArray($request),
        ]);
    }

    /**
     * Keluar dan cabut token yang sedang dipakai.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['message' => 'Berhasil keluar.']);
    }

    /**
     * Data akun yang sedang login beserta kedua sisi profilnya.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['workerProfile.city', 'employerProfile.city']);

        return response()->json([
            'data' => (new UserResource($user))->toArray($request),
        ]);
    }
}
