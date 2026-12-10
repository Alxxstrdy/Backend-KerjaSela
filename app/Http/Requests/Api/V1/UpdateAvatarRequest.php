<?php

namespace App\Http\Requests\Api\V1;

use App\Support\ProfileUploadLog;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAvatarRequest extends FormRequest
{
    public function authorize(): bool
    {
        $authorized = $this->user() !== null;

        ProfileUploadLog::info('Request upload avatar diterima endpoint', array_merge(
            ProfileUploadLog::requestContext($this),
            ['authorized' => $authorized],
        ));

        if (! $authorized) {
            ProfileUploadLog::warn('Request upload avatar ditolak karena tidak terautentikasi', [
                'response_status' => 401,
            ]);
        }

        return $authorized;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ];
    }

    protected function prepareForValidation()
    {
        ProfileUploadLog::info('Memulai validasi file avatar', [
            'rules' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'file' => ProfileUploadLog::uploadedFileContext($this->file('avatar')),
            'raw_files' => ProfileUploadLog::rawFilesContext(),
            'body_size_hint' => ProfileUploadLog::bodySizeHint(
                $this->header('Content-Length') ?? ($_SERVER['CONTENT_LENGTH'] ?? null)
            ),
        ]);

        parent::prepareForValidation();
    }

    protected function passedValidation()
    {
        ProfileUploadLog::info('Validasi file avatar lolos', [
            'file' => ProfileUploadLog::uploadedFileContext($this->file('avatar')),
            'raw_files' => ProfileUploadLog::rawFilesContext(),
        ]);

        parent::passedValidation();
    }

    protected function failedValidation(Validator $validator)
    {
        $rawFiles = ProfileUploadLog::rawFilesContext();
        $bodyHint = ProfileUploadLog::bodySizeHint(
            $this->header('Content-Length') ?? ($_SERVER['CONTENT_LENGTH'] ?? null)
        );
        $errorCode = $rawFiles['avatar']['error_code'] ?? null;

        $reason = 'Validasi Laravel menolak file avatar';

        if ($errorCode === UPLOAD_ERR_INI_SIZE) {
            $reason = 'Ukuran file melebihi batas upload_max_filesize PHP';
        } elseif ($errorCode === UPLOAD_ERR_NO_FILE) {
            $reason = 'PHP tidak menerima file pada field avatar';
        } elseif (($bodyHint['post_max_exceeded_suspected'] ?? false) === true) {
            $reason = 'Body request melebihi batas post_max_size PHP';
        }

        ProfileUploadLog::warn('Validasi file avatar gagal', [
            'reason' => $reason,
            'response_status' => 422,
            'errors' => $validator->errors()->toArray(),
            'file' => ProfileUploadLog::uploadedFileContext($this->file('avatar')),
            'raw_files' => $rawFiles,
            'body_size_hint' => $bodyHint,
        ]);

        parent::failedValidation($validator);
    }
}
