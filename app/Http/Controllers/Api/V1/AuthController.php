<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Daftarkan akun baru (satu akun tanpa role).
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = DB::transaction(function () use ($data): User {
            $user = User::create([
                'name' => $data['name'],
                'username' => $data['username'],
                'email' => $data['email'],
                'password' => $data['password'],
                'phone' => $data['phone'] ?? null,
                'email_verified_at' => now(),
                'is_active' => true,
            ]);

            Profile::create([
                'user_id' => $user->id,
                'headline' => $data['headline'] ?? null,
                'bio' => null,
                'city_id' => $data['city_id'] ?? null,
                'skills' => $data['skills'] ?? null,
                'completed_jobs_count' => 0,
                'company_name' => $data['company_name'] ?? null,
                'company_description' => $data['company_description'] ?? null,
                'company_logo_path' => $data['company_logo_path'] ?? null,
                'company_website' => $data['company_website'] ?? null,
                'rating_avg' => 0.00,
                'rating_count' => 0,
                'is_active' => true,
            ]);

            return $user;
        });

        $user->load(['profile.city']);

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
        $user->load(['profile.city']);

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
     * Data akun yang sedang login.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['profile.city']);

        return response()->json([
            'data' => (new UserResource($user))->toArray($request),
        ]);
    }
}
