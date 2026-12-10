<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Profil yang aman ditampilkan ke pengguna lain.
 * Email, nomor telepon, dan tanggal lahir tidak pernah ikut dikirim.
 *
 * @mixin User
 */
class PublicUserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'avatar_path' => $this->avatar_path,
            // Host mengikuti request yang masuk agar URL foto tetap
            // terjangkau dari perangkat mobile di jaringan yang sama.
            'avatar_url' => $this->avatar_path
                ? $request->getSchemeAndHttpHost().'/storage/'.ltrim($this->avatar_path, '/')
                : null,
            'is_active' => (bool) $this->is_active,
            // Peran diturunkan dari aktivitas nyata (lamaran/order/task), bukan input manual.
            'roles' => $this->publicRoles(),
            'profile' => $this->whenLoaded(
                'profile',
                fn ($profile) => (new ProfileResource($profile->loadMissing('city')))->toArray($request),
            ),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function publicRoles(): array
    {
        $roles = [];

        $isTasker = (int) ($this->applications_count ?? 0) > 0
            || (int) ($this->orders_as_worker_count ?? 0) > 0
            || ! empty($this->profile?->skills);

        if ($isTasker) {
            $roles[] = 'tasker';
        }

        if ((int) ($this->job_posts_count ?? 0) > 0) {
            $roles[] = 'client';
        }

        return $roles;
    }
}
