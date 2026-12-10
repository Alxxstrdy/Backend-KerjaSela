<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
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
            'email' => $this->email,
            'phone' => $this->phone,
            'avatar_path' => $this->avatar_path,
            // Selalu pakai host dari request yang sedang masuk supaya URL
            // tetap bisa diakses dari perangkat lain (Expo Go/LAN), bukan
            // terpaku pada APP_URL yang bisa berisi 127.0.0.1.
            'avatar_url' => $this->avatar_path
                ? $request->getSchemeAndHttpHost().'/storage/'.ltrim($this->avatar_path, '/')
                : null,
            'is_active' => (bool) $this->is_active,
            'profile' => $this->whenLoaded('profile', fn ($profile) => new ProfileResource($profile->loadMissing('city'))),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
