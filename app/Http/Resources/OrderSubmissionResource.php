<?php

namespace App\Http\Resources;

use App\Models\OrderSubmission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * @mixin OrderSubmission
 */
class OrderSubmissionResource extends JsonResource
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
            'note' => $this->note,
            'file_name' => $this->file_name,
            'path' => $this->path,
            'url' => $this->signedFileUrl(),
            'download_url' => $this->signedFileUrl(download: true),
            'mime' => $this->mime,
            'size' => $this->size !== null ? (int) $this->size : null,
            'revision_number' => (int) $this->revision_number,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * URL bertanda tangan berumur pendek agar berkas bisa dibuka langsung
     * oleh browser tanpa header Authorization.
     */
    private function signedFileUrl(bool $download = false): string
    {
        $parameters = ['submission' => $this->id];

        if ($download) {
            $parameters['download'] = 1;
        }

        return URL::temporarySignedRoute(
            'order-submissions.file',
            now()->addHour(),
            $parameters,
        );
    }
}
