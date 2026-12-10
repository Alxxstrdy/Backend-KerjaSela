<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateAvatarRequest;
use App\Http\Requests\Api\V1\UpdatePasswordRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\PublicUserResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ProfileUploadLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProfileController extends Controller
{
    private const PROFILE_RELATIONS = ['profile.city'];

    /**
     * Data diri + profil tunggal.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->load(self::PROFILE_RELATIONS);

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
            foreach ([
                'bio',
                'city_id',
                'company_name',
                'company_description',
                'company_website',
                'company_logo_path',
            ] as $field) {
                if (array_key_exists($field, $profileData)) {
                    $profile->{$field} = $profileData[$field];
                }
            }

            if (array_key_exists('date_of_birth', $profileData)) {
                $profile->date_of_birth = $profileData['date_of_birth'];
            }

            if (array_key_exists('skills', $profileData)) {
                $profile->skills = $this->cleanList($profileData['skills']);
            }

            if (! $profile->exists) {
                $profile->completed_jobs_count = 0;
                $profile->rating_avg = 0.00;
                $profile->rating_count = 0;
                $profile->is_active = true;
            }

            $profile->save();
        }

        $user->load(self::PROFILE_RELATIONS);

        return response()->json([
            'message' => 'Profil berhasil diperbarui.',
            'data' => (new UserResource($user))->toArray($request),
        ]);
    }

    /**
     * Unggah foto profil. Berkas disimpan di disk publik agar bisa dipakai
     * di profil publik dan daftar pelamar.
     */
    public function updateAvatar(UpdateAvatarRequest $request): JsonResponse
    {
        $user = $request->user();
        $oldPath = $user->avatar_path;
        $file = $request->file('avatar');

        ProfileUploadLog::info('Controller menerima avatar yang sudah tervalidasi', [
            'file' => ProfileUploadLog::uploadedFileContext($file),
            'old_avatar_present' => (bool) $oldPath,
            'storage_disk' => 'public',
            'storage_directory' => 'avatars',
        ]);

        // Simpan berkas baru lebih dulu. Foto lama baru dihapus setelah
        // penyimpanan berhasil agar kegagalan upload tidak menghilangkan
        // foto yang sedang dipakai.
        try {
            $path = $file->store('avatars', 'public');
        } catch (Throwable $exception) {
            ProfileUploadLog::error('Penyimpanan file avatar gagal', [
                'reason' => $exception->getMessage(),
                'exception' => $exception,
                'response_status' => 500,
            ]);

            throw $exception;
        }

        ProfileUploadLog::info('Penyimpanan file avatar selesai', [
            'stored' => (bool) $path,
            // Path relatif pada disk "public", bukan path absolut server.
            'storage_path' => $path ?: null,
        ]);

        if (! $path) {
            ProfileUploadLog::error('Penyimpanan file avatar tidak mengembalikan path', [
                'reason' => 'UploadedFile::store() mengembalikan nilai kosong',
                'response_status' => 500,
            ]);

            return response()->json([
                'message' => 'Foto profil gagal disimpan. Silakan coba lagi.',
            ], 500);
        }

        try {
            $user->avatar_path = $path;
            $saved = $user->save();
        } catch (Throwable $exception) {
            ProfileUploadLog::error('Update database avatar gagal', [
                'reason' => $exception->getMessage(),
                'exception' => $exception,
                'storage_path' => $path,
                'response_status' => 500,
            ]);

            throw $exception;
        }

        ProfileUploadLog::info('Update database avatar selesai', [
            'database_updated' => (bool) $saved,
            'storage_path' => $path,
            'old_avatar_present' => (bool) $oldPath,
        ]);

        if ($oldPath && $oldPath !== $path && Storage::disk('public')->exists($oldPath)) {
            $deleted = Storage::disk('public')->delete($oldPath);

            ProfileUploadLog::info('Avatar lama dihapus', [
                'deleted' => (bool) $deleted,
            ]);
        }

        $user->load(self::PROFILE_RELATIONS);
        $data = (new UserResource($user))->toArray($request);

        ProfileUploadLog::info('Respons sukses upload avatar dikirim', [
            'response_status' => 200,
            'storage_path' => $path,
            'avatar_url_available' => array_key_exists('avatar_url', $data),
            'avatar_url' => $data['avatar_url'] ?? null,
            'message' => 'Foto profil berhasil diperbarui.',
        ]);

        return response()->json([
            'message' => 'Foto profil berhasil diperbarui.',
            'data' => $data,
        ]);
    }

    /**
     * Hapus foto profil.
     */
    public function destroyAvatar(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->avatar_path) {
            Storage::disk('public')->delete($user->avatar_path);
        }

        $user->avatar_path = null;
        $user->save();

        $user->load(self::PROFILE_RELATIONS);

        return response()->json([
            'message' => 'Foto profil dihapus.',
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
     * Memakai resource khusus agar email dan nomor telepon tidak pernah bocor.
     */
    public function publicProfile(Request $request, string $username): JsonResponse
    {
        $user = User::where('username', $username)
            ->where('is_active', true)
            ->with(self::PROFILE_RELATIONS)
            ->withCount(['jobPosts', 'applications', 'ordersAsWorker'])
            ->first();

        if (! $user) {
            return response()->json([
                'message' => 'Profil tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'data' => (new PublicUserResource($user))->resolve($request),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function cleanList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $clean = array_values(array_filter(array_map(
            fn ($value) => is_string($value) ? trim($value) : '',
            $values,
        )));

        return array_values(array_unique($clean));
    }
}
