<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\OrderSubmission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderSubmissionController extends Controller
{
    /**
     * Sajikan berkas bukti hasil kerja.
     *
     * Endpoint ini sengaja berada di luar middleware auth:sanctum karena
     * dipakai oleh image viewer / fetch yang tidak mengirim header
     * Authorization. Keabsahan akses dijaga oleh tanda tangan sementara yang
     * dibuat di OrderSubmissionResource; tanda tangan, masa berlaku, dan
     * status privat file tetap diverifikasi di sini.
     */
    public function file(Request $request, OrderSubmission $submission): StreamedResponse
    {
        abort_unless(
            $request->hasValidSignature(),
            403,
            'Tautan berkas tidak valid atau kedaluwarsa.',
        );

        $submission->loadMissing('order');
        $order = $submission->order;

        abort_unless($order !== null, 403, 'Akses tidak diizinkan.');

        $user = $request->user();

        if ($user && $user->id !== $order->worker_id && $user->id !== $order->employer_id) {
            abort(403, 'Anda tidak berhak mengakses berkas ini.');
        }

        abort_unless(
            Storage::disk('local')->exists($submission->path),
            404,
            'Berkas bukti hasil kerja tidak ditemukan.',
        );

        $filename = basename(str_replace(["\r", "\n"], '', $submission->file_name ?: basename($submission->path)));
        $detectedMime = Storage::disk('local')->mimeType($submission->path);
        $mime = is_string($detectedMime) && $detectedMime !== ''
            ? $detectedMime
            : ($submission->mime ?: 'application/octet-stream');

        return Storage::disk('local')->response(
            $submission->path,
            $filename,
            [
                'Content-Type' => $mime,
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'no-referrer',
                'Cache-Control' => 'private, no-store, max-age=0, must-revalidate',
                'X-Robots-Tag' => 'noindex, nofollow',
            ],
            $request->boolean('download') ? 'attachment' : 'inline',
        );
    }
}
