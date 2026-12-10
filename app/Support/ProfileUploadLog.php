<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Logging terstruktur untuk alur upload foto profil.
 *
 * Semua entri memakai prefix [PROFILE_UPLOAD] dan ditulis ke channel
 * khusus `profile_upload` (storage/logs/profile-upload.log) agar mudah
 * dipantau dengan tail -f tanpa bercampur log aplikasi lain.
 */
class ProfileUploadLog
{
    private const PREFIX = '[PROFILE_UPLOAD]';

    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'token',
        'access_token',
        'refresh_token',
        'authorization',
        'email',
        'phone',
        'remember_token',
    ];

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function warn(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /**
     * Informasi request yang aman. Tidak menyertakan header Authorization,
     * body field values, email, telepon, atau path absolut.
     *
     * @return array<string, mixed>
     */
    public static function requestContext(Request $request): array
    {
        $contentLength = $request->header('Content-Length') ?? ($_SERVER['CONTENT_LENGTH'] ?? null);

        return [
            'time' => now()->toIso8601String(),
            'method' => $request->getRealMethod(),
            'path' => $request->path(),
            'content_type' => $request->header('Content-Type'),
            'content_length' => $contentLength,
            'authenticated' => $request->user() !== null,
            'post_field_names' => array_keys($request->request->all()),
            'raw_file_field_names' => array_keys($_FILES),
            'php_upload_max_filesize' => ini_get('upload_max_filesize'),
            'php_post_max_size' => ini_get('post_max_size'),
            'body_size_hint' => self::bodySizeHint($contentLength),
        ];
    }

    /**
     * Ringkasan $_FILES tanpa tmp_name absolut dan tanpa isi file.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function rawFilesContext(): array
    {
        $files = [];

        foreach ($_FILES as $field => $file) {
            $error = $file['error'] ?? null;

            $files[$field] = [
                'client_name' => self::sanitizeFileName($file['name'] ?? null),
                'client_type' => $file['type'] ?? null,
                'tmp_uploaded_file' => isset($file['tmp_name']) && is_uploaded_file($file['tmp_name']),
                'error_code' => is_numeric($error) ? (int) $error : $error,
                'error_message' => self::uploadErrorMessage($error),
                'size' => $file['size'] ?? null,
            ];
        }

        return $files;
    }

    /**
     * Informasi file setelah Laravel menerimanya sebagai UploadedFile.
     *
     * @return array<string, mixed>
     */
    public static function uploadedFileContext(?UploadedFile $file): array
    {
        if (! $file) {
            return ['received' => false];
        }

        $error = $file->getError();
        $isValid = $error === UPLOAD_ERR_OK;
        $realPath = $isValid ? $file->getRealPath() : false;
        $size = $file->getSize();
        $serverMimeType = null;

        // getMimeType() melempar exception bila berkas gagal diunggah PHP
        // (tmp_name kosong). Jangan panggil pada kondisi tersebut agar logging
        // tidak mengubah perilaku validasi aplikasi.
        if ($isValid && $realPath !== false) {
            try {
                $serverMimeType = $file->getMimeType();
            } catch (Throwable $exception) {
                $serverMimeType = 'unavailable: '.self::sanitizeString($exception->getMessage());
            }
        }

        return [
            'received' => true,
            'client_name' => self::sanitizeFileName($file->getClientOriginalName()),
            'client_mime_type' => $file->getClientMimeType(),
            'server_mime_type' => $serverMimeType,
            'extension' => $file->getClientOriginalExtension(),
            'size' => $size === false ? null : $size,
            'php_upload_error_code' => $error,
            'php_upload_error_message' => self::uploadErrorMessage($error),
            'is_valid_upload' => $isValid && $file->isValid(),
            'is_readable' => $realPath !== false && is_readable($realPath),
        ];
    }

    /**
     * Deteksi indikasi body request melebihi post_max_size. Pada kasus ini
     * PHP mengosongkan $_POST dan $_FILES sehingga request terlihat "kosong".
     *
     * @return array<string, mixed>
     */
    public static function bodySizeHint(mixed $contentLength): array
    {
        $length = is_numeric($contentLength) ? (int) $contentLength : 0;
        $postMax = self::parseSize((string) ini_get('post_max_size'));

        return [
            'content_length' => $length,
            'post_max_size' => ini_get('post_max_size'),
            'post_max_exceeded_suspected' => $length > 0
                && $postMax > 0
                && $length > $postMax
                && empty($_POST)
                && empty($_FILES),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private static function write(string $level, string $message, array $context): void
    {
        Log::channel('profile_upload')->{$level}(
            self::PREFIX.' '.$message,
            self::sanitizeContext($context),
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private static function sanitizeContext(array $context): array
    {
        $clean = [];

        foreach ($context as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $clean[$key] = '[REDACTED]';

                continue;
            }

            $clean[$key] = self::sanitizeValue($value);
        }

        return $clean;
    }

    private static function sanitizeValue(mixed $value): mixed
    {
        if ($value instanceof Throwable) {
            return [
                'class' => get_class($value),
                'message' => self::sanitizeString($value->getMessage()),
                'code' => $value->getCode(),
                'file' => basename($value->getFile()),
                'line' => $value->getLine(),
                'trace' => array_slice(
                    array_map(
                        static fn (array $frame): string => sprintf(
                            '%s:%s %s',
                            basename($frame['file'] ?? 'unknown'),
                            $frame['line'] ?? '?',
                            $frame['function'] ?? 'unknown',
                        ),
                        $value->getTrace(),
                    ),
                    0,
                    10,
                ),
            ];
        }

        if ($value instanceof DateTimeInterface) {
            return $value->toIso8601String();
        }

        if (is_array($value)) {
            return self::sanitizeContext($value);
        }

        if (is_string($value)) {
            return self::sanitizeString($value);
        }

        if (is_object($value)) {
            return '[object '.get_class($value).']';
        }

        return $value;
    }

    private static function sanitizeString(string $value): string
    {
        $value = preg_replace('/Bearer\s+[A-Za-z0-9._-]+/i', 'Bearer [REDACTED]', $value) ?? $value;
        $value = preg_replace('/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/', '[EMAIL_REDACTED]', $value) ?? $value;

        return strlen($value) > 2000 ? substr($value, 0, 2000).'...[truncated]' : $value;
    }

    private static function sanitizeFileName(mixed $name): ?string
    {
        if (! is_string($name) || $name === '') {
            return null;
        }

        $name = basename($name);
        $name = preg_replace('/[^\w.-]/u', '_', $name) ?? $name;

        return strlen($name) > 120 ? substr($name, 0, 120).'...' : $name;
    }

    private static function uploadErrorMessage(mixed $code): ?string
    {
        if (! is_numeric($code)) {
            return null;
        }

        return match ((int) $code) {
            UPLOAD_ERR_OK => 'UPLOAD_ERR_OK',
            UPLOAD_ERR_INI_SIZE => 'UPLOAD_ERR_INI_SIZE (melebihi upload_max_filesize PHP)',
            UPLOAD_ERR_FORM_SIZE => 'UPLOAD_ERR_FORM_SIZE',
            UPLOAD_ERR_PARTIAL => 'UPLOAD_ERR_PARTIAL',
            UPLOAD_ERR_NO_FILE => 'UPLOAD_ERR_NO_FILE',
            UPLOAD_ERR_NO_TMP_DIR => 'UPLOAD_ERR_NO_TMP_DIR',
            UPLOAD_ERR_CANT_WRITE => 'UPLOAD_ERR_CANT_WRITE',
            UPLOAD_ERR_EXTENSION => 'UPLOAD_ERR_EXTENSION',
            default => 'UNKNOWN_UPLOAD_ERROR',
        };
    }

    private static function parseSize(string $size): int
    {
        $size = trim($size);
        $unit = strtolower(substr($size, -1));
        $number = (float) $size;

        return match ($unit) {
            'g' => (int) ($number * 1024 * 1024 * 1024),
            'm' => (int) ($number * 1024 * 1024),
            'k' => (int) ($number * 1024),
            default => (int) $number,
        };
    }
}
