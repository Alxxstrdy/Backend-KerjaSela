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
     * dipakai langsung oleh browser (mis. atribut src pada tag img) yang
     * tidak bisa mengirim header Authorization. Keabsahan akses dijaga oleh
     * tanda tangan sementara yang dibuat di OrderSubmissionResource.
     */
    public function file(Request $request, OrderSubmission $submission): StreamedResponse
    {
        abort_unless(
            Storage::disk('local')->exists($submission->path),
            404,
            'Berkas bukti hasil kerja tidak ditemukan.',
        );

        $filename = $submission->file_name ?: basename($submission->path);

        return Storage::disk('local')->response(
            $submission->path,
            $filename,
            ['Content-Type' => $submission->mime ?: 'application/octet-stream'],
            $request->boolean('download') ? 'attachment' : 'inline',
        );
    }
}
