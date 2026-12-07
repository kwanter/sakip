<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SecureFileUploadMiddleware
{
    /**
     * Signatures shorter than this are only checked in text uploads.
     *
     * Office documents are ZIP containers. Over a few megabytes of compressed
     * bytes a two-byte tag like "<%" shows up by chance hundreds of times, so
     * scanning binaries for it would reject real evidence. Short server tags
     * only mean something in server-parsed text anyway.
     */
    protected const BINARY_SAFE_MIN_SIGNATURE_LENGTH = 5;

    /**
     * Allowed MIME types for file uploads.
     *
     * SECURITY: Archive types (zip, rar) removed due to inability to scan
     * nested content for malicious files. If archives are needed, implement
     * proper extraction and scanning of all contained files.
     *
     * SECURITY: SVG removed - can contain embedded JavaScript/XSS vectors
     */
    protected array $allowedMimeTypes = [
        // Documents
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'text/plain',
        'text/csv',

        // Images
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    ];

    /**
     * Allowed file extensions.
     *
     * SECURITY: Archive extensions (zip, rar) removed. Archives could contain
     * malicious files that bypass security checks.
     *
     * SECURITY: SVG removed - can contain embedded JavaScript/XSS vectors
     */
    protected array $allowedExtensions = [
        'pdf',
        'doc',
        'docx',
        'xls',
        'xlsx',
        'ppt',
        'pptx',
        'txt',
        'csv',
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp',
    ];

    /**
     * Dangerous file extensions that should never be allowed.
     */
    protected array $dangerousExtensions = [
        'php',
        'phtml',
        'php3',
        'php4',
        'php5',
        'phps',
        'pht',
        'exe',
        'com',
        'bat',
        'cmd',
        'sh',
        'bash',
        'ps1',
        'js',
        'vbs',
        'jar',
        'app',
        'dmg',
        'msi',
        'sql',
        'sqlite',
        'db',
    ];

    /**
     * Maximum file size in bytes (default: 10MB).
     */
    protected int $maxFileSize = 10485760; // 10MB

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->validateUploadedFiles($request->allFiles());

        return $next($request);
    }

    /**
     * Run the upload checks over files keyed the way Request::allFiles()
     * returns them. Callers that must authorize before any upload is inspected
     * reuse this seam; a failure throws the same 422 HttpException as the
     * route middleware.
     *
     * @param  array<string, UploadedFile|array<int, UploadedFile>>  $files
     */
    public function validateUploadedFiles(array $files): void
    {
        // Every uploaded file is checked individually; the per-request file
        // count is capped by the controller validation.
        foreach ($files as $key => $file) {
            if (is_array($file)) {
                foreach ($file as $singleFile) {
                    $this->validateSingleFile($singleFile, $key);
                }
            } else {
                $this->validateSingleFile($file, $key);
            }
        }
    }

    /**
     * Validate a single uploaded file.
     *
     * @param  UploadedFile  $file
     *
     * @throws HttpException
     */
    protected function validateSingleFile($file, string $fieldName): void
    {
        if (! $file->isValid()) {
            Log::warning('Invalid file upload attempt', [
                'field' => $fieldName,
                'error' => $file->getErrorMessage(),
                'ip' => request()->ip(),
            ]);

            abort(422, 'Invalid file upload: '.$file->getErrorMessage());
        }

        // Check file size
        if ($file->getSize() > $this->maxFileSize) {
            Log::warning('File size exceeded', [
                'field' => $fieldName,
                'size' => $file->getSize(),
                'max_size' => $this->maxFileSize,
                'ip' => request()->ip(),
            ]);

            abort(
                422,
                'File size exceeds maximum allowed size of '.
                $this->formatBytes($this->maxFileSize),
            );
        }

        // Check for dangerous extensions
        $extension = strtolower($file->getClientOriginalExtension());

        if (in_array($extension, $this->dangerousExtensions)) {
            Log::warning('Dangerous file extension blocked', [
                'field' => $fieldName,
                'extension' => $extension,
                'filename' => $file->getClientOriginalName(),
                'ip' => request()->ip(),
            ]);

            abort(422, 'File type not allowed for security reasons.');
        }

        // Check allowed extensions
        if (! in_array($extension, $this->allowedExtensions)) {
            Log::warning('Disallowed file extension', [
                'field' => $fieldName,
                'extension' => $extension,
                'filename' => $file->getClientOriginalName(),
                'ip' => request()->ip(),
            ]);

            abort(
                422,
                'File extension .'.
                $extension.
                ' is not allowed. Allowed types: '.
                implode(', ', $this->allowedExtensions),
            );
        }

        // Check MIME type
        $mimeType = $file->getMimeType();

        if (! in_array($mimeType, $this->allowedMimeTypes)) {
            Log::warning('Disallowed MIME type', [
                'field' => $fieldName,
                'mime_type' => $mimeType,
                'extension' => $extension,
                'filename' => $file->getClientOriginalName(),
                'ip' => request()->ip(),
            ]);

            abort(422, 'File type '.$mimeType.' is not allowed.');
        }

        // Check for double extensions (e.g., file.php.jpg)
        $filename = $file->getClientOriginalName();
        if ($this->hasDoubleExtension($filename)) {
            Log::warning('Double extension detected', [
                'field' => $fieldName,
                'filename' => $filename,
                'ip' => request()->ip(),
            ]);

            abort(
                422,
                'Files with double extensions are not allowed for security reasons.',
            );
        }

        // Additional security check: verify MIME type matches extension
        if (! $this->mimeTypeMatchesExtension($mimeType, $extension)) {
            Log::warning('MIME type mismatch with extension', [
                'field' => $fieldName,
                'mime_type' => $mimeType,
                'extension' => $extension,
                'filename' => $filename,
                'ip' => request()->ip(),
            ]);

            abort(422, 'File content does not match its extension.');
        }

        // Check for executable content in the file
        if ($this->containsExecutableContent($file)) {
            Log::warning('Executable content detected in uploaded file', [
                'field' => $fieldName,
                'filename' => $filename,
                'mime_type' => $mimeType,
                'ip' => request()->ip(),
            ]);

            abort(422, 'File contains potentially dangerous content.');
        }

        // Log successful upload validation
        Log::info('File upload validated successfully', [
            'field' => $fieldName,
            'filename' => $filename,
            'size' => $file->getSize(),
            'mime_type' => $mimeType,
            'extension' => $extension,
        ]);
    }

    /**
     * Check if filename has double extension.
     */
    protected function hasDoubleExtension(string $filename): bool
    {
        // Count dots in filename (excluding the final extension)
        $parts = explode('.', $filename);

        if (count($parts) < 3) {
            return false;
        }

        // Check if any part before the last extension is a dangerous extension
        array_pop($parts); // Remove the last extension

        foreach ($parts as $part) {
            if (in_array(strtolower($part), $this->dangerousExtensions)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify that MIME type matches the file extension.
     */
    protected function mimeTypeMatchesExtension(
        string $mimeType,
        string $extension,
    ): bool {
        $mimeTypeMap = [
            'pdf' => ['application/pdf'],
            'doc' => ['application/msword'],
            'docx' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ],
            'xls' => ['application/vnd.ms-excel'],
            'xlsx' => [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ],
            'ppt' => ['application/vnd.ms-powerpoint'],
            'pptx' => [
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            ],
            'txt' => ['text/plain'],
            'csv' => ['text/csv', 'text/plain', 'application/csv'],
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'gif' => ['image/gif'],
            'webp' => ['image/webp'],
        ];

        $allowedMimes = $mimeTypeMap[$extension] ?? [];

        return in_array($mimeType, $allowedMimes);
    }

    /**
     * Check whether the file contains executable content.
     *
     * SECURITY: the whole file is scanned, not only its first kilobyte. A
     * clean header followed by a script payload used to pass as an image. The
     * file is read in windows with an overlap of the longest signature, so a
     * signature straddling a window boundary is still found. The size cap in
     * validateSingleFile() bounds the work.
     *
     * @param  UploadedFile  $file
     */
    protected function containsExecutableContent($file): bool
    {
        $signatures = $this->signaturesFor($file->getMimeType());
        $overlap = max(array_map('strlen', $signatures)) - 1;

        $handle = fopen($file->getRealPath(), 'rb');

        // SECURITY: a file that cannot be read cannot be proven clean.
        if ($handle === false) {
            return true;
        }

        $carry = '';

        try {
            while (! feof($handle)) {
                $chunk = fread($handle, 65536);

                if ($chunk === false) {
                    return true;
                }

                $window = $carry.$chunk;

                foreach ($signatures as $signature) {
                    if (stripos($window, $signature) !== false) {
                        return true;
                    }
                }

                $carry = substr($chunk, -$overlap);
            }
        } finally {
            fclose($handle);
        }

        return false;
    }

    /**
     * Signatures to scan for, by MIME type: everything for text, only the
     * unambiguous long ones for binaries.
     *
     * @return string[]
     */
    private static function signaturesFor(string $mimeType): array
    {
        $all = self::maliciousPatterns();

        if (str_starts_with($mimeType, 'text/')) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            fn (string $signature): bool => strlen($signature) >= self::BINARY_SAFE_MIN_SIGNATURE_LENGTH,
        ));
    }

    /**
     * Format bytes to human-readable format.
     */
    protected function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        } elseif ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2).' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 2).' KB';
        }

        return $bytes.' bytes';
    }

    /**
     * Set custom allowed MIME types.
     *
     * @return $this
     */
    public function setAllowedMimeTypes(array $mimeTypes): self
    {
        $this->allowedMimeTypes = $mimeTypes;

        return $this;
    }

    /**
     * Set custom maximum file size.
     *
     * @return $this
     */
    public function setMaxFileSize(int $bytes): self
    {
        $this->maxFileSize = $bytes;

        return $this;
    }

    /**
     * Get the list of malicious content patterns to scan.
     *
     * @return string[]
     */
    private static function maliciousPatterns(): array
    {
        $php = '<?'.'php';
        $short = '<?'.'=';
        $asp = '<'.'%';
        $script = '<'.'script';
        $eval_call = 'ev'.'al(';
        $exec_call = 'ex'.'ec(';
        $system_call = 'sy'.'stem(';
        $passthru_call = 'pa'.'ssthru(';
        $shell_exec_call = 'sh'.'ell_exec(';
        $b64 = 'ba'.'se64_decode(';

        return [
            $php, $short, $asp, $script,
            $eval_call, $exec_call, $system_call,
            $passthru_call, $shell_exec_call, $b64,
        ];
    }
}
