<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SupabaseStorageService
{
    /**
     * Determine whether Supabase Storage credentials are configured.
     */
    public static function isConfigured(): bool
    {
        return static::baseUrl() !== '' && static::serviceKey() !== '';
    }

    /**
     * Return the normalized Supabase project base URL without trailing slashes or /rest/v1.
     */
    public static function baseUrl(): string
    {
        $raw = trim((string) config('services.supabase.url', ''));

        if ($raw === '') {
            return '';
        }

        $cleaned = rtrim((string) preg_replace('#/rest/v1/?$#i', '', rtrim($raw, '/')), '/');

        if (str_starts_with($cleaned, 'http://') && ! str_starts_with($cleaned, 'http://localhost') && ! str_starts_with($cleaned, 'http://127.0.0.1')) {
            $cleaned = 'https://'.substr($cleaned, 7);
        }

        return $cleaned;
    }

    /**
     * Return the configured Supabase service role / secret API key.
     */
    public static function serviceKey(): string
    {
        return trim((string) config('services.supabase.service_key', ''));
    }

    /**
     * Return the configured Supabase Storage bucket name.
     */
    public static function bucket(): string
    {
        $bucket = trim((string) config('services.supabase.bucket', 'portfolio-media'), '/');

        return $bucket !== '' ? $bucket : 'portfolio-media';
    }

    /**
     * Return the public object base prefix for the configured Supabase bucket.
     */
    public static function publicBucketPrefix(): string
    {
        $baseUrl = static::baseUrl();

        if ($baseUrl === '') {
            return '';
        }

        return sprintf('%s/storage/v1/object/public/%s/', $baseUrl, static::bucket());
    }

    /**
     * Check whether the given URL belongs to the configured Supabase Storage bucket.
     */
    public static function isManagedPublicUrl(?string $url): bool
    {
        if (empty($url) || ! static::isConfigured()) {
            return false;
        }

        $prefix = static::publicBucketPrefix();

        return $prefix !== '' && str_starts_with(trim($url), $prefix);
    }

    /**
     * Upload a file to Supabase Storage (or fallback to local public disk if unconfigured)
     * and return its permanent public URL.
     */
    public static function upload(UploadedFile $file, string $folder = 'uploads'): string
    {
        return static::uploadWithDetails($file, $folder)['url'];
    }

    /**
     * Upload a file and return detailed metadata including url, path, and disk.
     *
     * @return array{url: string, path: string, disk: string}
     */
    public static function uploadWithDetails(UploadedFile $file, string $folder = 'uploads'): array
    {
        $cleanFolder = static::sanitizeFolder($folder);

        if (! static::isConfigured()) {
            $storedPath = $file->store($cleanFolder, 'public');

            return [
                'url' => asset('storage/'.$storedPath),
                'path' => $storedPath,
                'disk' => 'public',
            ];
        }

        $baseUrl = static::baseUrl();
        $serviceKey = static::serviceKey();
        $bucket = static::bucket();

        $extension = static::resolveExtension($file);
        $objectPath = sprintf('%s/%s.%s', $cleanFolder, Str::uuid()->toString(), $extension);

        $realPath = $file->getRealPath();
        $contents = $realPath !== false ? file_get_contents($realPath) : false;

        if ($contents === false) {
            throw new RuntimeException('Unable to read uploaded file contents.');
        }

        $mimeType = $file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream';
        $endpoint = sprintf('%s/storage/v1/object/%s/%s', $baseUrl, $bucket, $objectPath);

        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$serviceKey,
            'apikey' => $serviceKey,
            'x-upsert' => 'true',
        ])
            ->withBody($contents, $mimeType)
            ->timeout(30)
            ->post($endpoint);

        if ($response->failed()) {
            Log::error('Supabase Storage upload failed.', [
                'endpoint' => $endpoint,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw new RuntimeException(
                sprintf('Supabase Storage upload failed with HTTP status %d.', $response->status())
            );
        }

        return [
            'url' => sprintf('%s/storage/v1/object/public/%s/%s', $baseUrl, $bucket, $objectPath),
            'path' => $objectPath,
            'disk' => 'supabase',
        ];
    }

    /**
     * Delete an object from Supabase Storage using its permanent public URL.
     * Only deletes if the URL matches the configured project and bucket; ignores errors silently.
     */
    public static function deleteByPublicUrl(?string $url): bool
    {
        if (! static::isManagedPublicUrl($url)) {
            return false;
        }

        $prefix = static::publicBucketPrefix();
        $rawPath = substr(trim((string) $url), strlen($prefix));
        $objectPath = ltrim(explode('?', $rawPath, 2)[0], '/');

        return static::deleteByPath($objectPath);
    }

    /**
     * Delete an object from Supabase Storage by its bucket-relative path, ignoring errors silently.
     */
    public static function deleteByPath(?string $objectPath): bool
    {
        if (empty($objectPath) || ! static::isConfigured()) {
            return false;
        }

        $cleanPath = ltrim(trim($objectPath), '/');

        if ($cleanPath === '' || str_contains($cleanPath, '..')) {
            return false;
        }

        try {
            $baseUrl = static::baseUrl();
            $serviceKey = static::serviceKey();
            $bucket = static::bucket();

            $endpoint = sprintf('%s/storage/v1/object/%s/%s', $baseUrl, $bucket, $cleanPath);

            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$serviceKey,
                'apikey' => $serviceKey,
            ])
                ->timeout(15)
                ->delete($endpoint);

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Sanitize target folder path for safe object storage keys.
     */
    private static function sanitizeFolder(string $folder): string
    {
        $clean = trim($folder, '/');
        $clean = (string) preg_replace('/[^a-zA-Z0-9_\-\/]/', '', $clean);
        $clean = (string) preg_replace('#/+#', '/', $clean);
        $clean = trim($clean, '/');

        return $clean !== '' ? $clean : 'uploads';
    }

    /**
     * Resolve a safe lowercase file extension from the uploaded file.
     */
    private static function resolveExtension(UploadedFile $file): string
    {
        $ext = strtolower((string) ($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin'));
        $ext = (string) preg_replace('/[^a-z0-9]/', '', $ext);

        return $ext !== '' ? $ext : 'bin';
    }
}
