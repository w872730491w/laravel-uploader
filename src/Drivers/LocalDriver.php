<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Drivers;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Lanyunit\FileSystem\Uploader\Contracts\UploadDriverInterface;
use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Data\PresignResult;
use Lanyunit\FileSystem\Uploader\Data\UploadResult;
use Lanyunit\FileSystem\Uploader\Exceptions\UploaderException;
use Override;

/**
 * 本地存储直传驱动：签发加密短期 Ticket，接收时强制校验真实 MIME（finfo）、扩展名、大小与哈希，禁止路径穿越。
 */
final readonly class LocalDriver implements UploadDriverInterface
{
    #[Override]
    public function name(): string
    {
        return 'local';
    }

    #[Override]
    public function presign(array $config, PresignRequest $request, string $objectKey): PresignResult
    {
        $local = is_array($config['local'] ?? null) ? $config['local'] : [];
        $disk = in_array($local['disk'] ?? null, ['public', 'local'], true)
            ? (string) $local['disk']
            : 'public';
        $expireAt = now()->addSeconds(max(60, (int) ($config['expire_time'] ?? 1800)))->getTimestamp();

        $alreadyExists = $request->hash !== null && Storage::disk($disk)->exists($objectKey);

        $ticketPayload = [
            'driver' => $this->name(),
            'disk' => $disk,
            'key' => $objectKey,
            'max_size' => $request->maxSizeBytes,
            'allowed_extensions' => $request->allowedExtensions,
            'allowed_mimes' => $request->allowedMimes,
            'expire_at' => $expireAt,
            'uploader_id' => $request->uploaderId,
            'portal' => $request->portal,
            'expected_hash' => $request->hash,
        ];

        $ticket = Crypt::encryptString((string) json_encode($ticketPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return new PresignResult(
            driver: $this->name(),
            method: 'POST',
            uploadUrl: $this->resolveLocalUploadUrl($request->localUploadUrl),
            fileField: 'file',
            headers: ['Accept' => 'application/json'],
            fields: ['ticket' => $ticket],
            key: $objectKey,
            url: $this->resolvePublicUrl($disk, $objectKey, is_string($local['domain'] ?? null) ? $local['domain'] : null),
            expireAt: $expireAt,
            maxSize: $request->maxSizeBytes,
            allowedExtensions: $request->allowedExtensions,
            alreadyExists: $alreadyExists,
            expectsCallbackResponse: true,
        );
    }

    /**
     * Verify signed upload ticket, inspect real file content/MIME, and store atomically.
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>  $forbiddenExtensions
     */
    public function receive(
        UploadedFile $file,
        string $ticketToken,
        array $config,
        array $forbiddenExtensions = [],
        ?string $portal = null,
    ): UploadResult {
        $ticket = $this->decodeTicket($ticketToken);

        if ($ticket['portal'] !== $portal) {
            throw new UploaderException('上传凭证与当前端不匹配', 403);
        }

        if (time() > $ticket['expire_at']) {
            throw new UploaderException('上传凭证已过期，请重新获取', 401);
        }

        if (! $file->isValid()) {
            throw new UploaderException('上传文件无效或传输中断', 400);
        }

        $size = (int) $file->getSize();
        if ($size <= 0 || $size > $ticket['max_size']) {
            throw new UploaderException('文件大小超出允许限制', 413);
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if (
            $extension === ''
            || in_array($extension, $forbiddenExtensions, true)
            || ! in_array($extension, $ticket['allowed_extensions'], true)
        ) {
            throw new UploaderException('不允许上传该文件扩展名', 422);
        }

        $realPath = $file->getRealPath();
        $realMime = $this->detectRealMimeType($file, $realPath);
        if (! $this->matchesAllowedMime($realMime, $ticket['allowed_mimes'])) {
            throw new UploaderException("文件内容类型不受支持（{$realMime}）", 422);
        }

        $actualHash = is_string($realPath) && $realPath !== '' ? hash_file('sha256', $realPath) : null;
        if (
            is_string($ticket['expected_hash'])
            && $ticket['expected_hash'] !== ''
            && is_string($actualHash)
            && ! hash_equals(strtolower($ticket['expected_hash']), strtolower($actualHash))
        ) {
            throw new UploaderException('文件哈希校验不通过，请重试上传', 422);
        }

        $key = $this->assertSafeObjectKey($ticket['key']);
        $directory = dirname($key);
        $directory = $directory === '.' ? '' : $directory;
        $filename = basename($key);

        $disk = $ticket['disk'];
        $storedPath = Storage::disk($disk)->putFileAs(
            $directory,
            $file,
            $filename,
            ['visibility' => $disk === 'public' ? 'public' : 'private'],
        );

        if ($storedPath === false) {
            throw new UploaderException('文件保存失败，请稍后重试', 500);
        }

        $local = is_array($config['local'] ?? null) ? $config['local'] : [];

        return new UploadResult(
            driver: $this->name(),
            key: $storedPath,
            url: $this->resolvePublicUrl($disk, $storedPath, is_string($local['domain'] ?? null) ? $local['domain'] : null),
            size: $size,
            mimeType: $realMime,
            originalName: $file->getClientOriginalName(),
            hash: is_string($actualHash) ? $actualHash : null,
        );
    }

    /**
     * @return array{
     *     driver: string,
     *     disk: string,
     *     key: string,
     *     max_size: int,
     *     allowed_extensions: list<string>,
     *     allowed_mimes: list<string>,
     *     expire_at: int,
     *     uploader_id: ?int,
     *     portal: ?string,
     *     expected_hash: ?string
     * }
     */
    private function decodeTicket(string $ticketToken): array
    {
        try {
            $json = Crypt::decryptString($ticketToken);
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw new UploaderException('无效的上传凭证', 401);
        }

        if (
            ! is_array($decoded)
            || ($decoded['driver'] ?? null) !== $this->name()
            || ! is_string($decoded['disk'] ?? null)
            || ! is_string($decoded['key'] ?? null)
            || ! is_int($decoded['max_size'] ?? null)
            || ! is_int($decoded['expire_at'] ?? null)
            || ! is_array($decoded['allowed_extensions'] ?? null)
            || ! is_array($decoded['allowed_mimes'] ?? null)
            || (isset($decoded['portal']) && ! is_string($decoded['portal']))
        ) {
            throw new UploaderException('上传凭证结构无效', 401);
        }

        return [
            'driver' => $decoded['driver'],
            'disk' => in_array($decoded['disk'], ['public', 'local'], true) ? $decoded['disk'] : 'public',
            'key' => $decoded['key'],
            'max_size' => $decoded['max_size'],
            'allowed_extensions' => array_values(array_map('strval', $decoded['allowed_extensions'])),
            'allowed_mimes' => array_values(array_map('strval', $decoded['allowed_mimes'])),
            'expire_at' => $decoded['expire_at'],
            'uploader_id' => is_int($decoded['uploader_id'] ?? null) ? $decoded['uploader_id'] : null,
            'portal' => $decoded['portal'] ?? null,
            'expected_hash' => is_string($decoded['expected_hash'] ?? null) ? $decoded['expected_hash'] : null,
        ];
    }

    private function detectRealMimeType(UploadedFile $file, string|false $realPath): string
    {
        if (is_string($realPath) && $realPath !== '' && is_file($realPath) && class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->file($realPath);
            if (is_string($detected) && $detected !== '') {
                return $detected;
            }
        }

        return (string) ($file->getMimeType() ?? 'application/octet-stream');
    }

    /**
     * @param  list<string>  $allowedMimes
     */
    private function matchesAllowedMime(string $actualMime, array $allowedMimes): bool
    {
        foreach ($allowedMimes as $pattern) {
            if ($pattern === '*' || $pattern === $actualMime) {
                return true;
            }

            if (str_ends_with($pattern, '/*')) {
                $prefix = substr($pattern, 0, -1);
                if (str_starts_with($actualMime, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function assertSafeObjectKey(string $key): string
    {
        $normalized = ltrim(str_replace('\\', '/', $key), '/');

        if ($normalized === '' || str_contains($normalized, '..') || str_contains($normalized, "\0")) {
            throw new UploaderException('非法的上传目标路径', 422);
        }

        return $normalized;
    }

    private function resolveLocalUploadUrl(?string $overrideUrl): string
    {
        if ($overrideUrl !== null && trim($overrideUrl) !== '') {
            return trim($overrideUrl);
        }

        $routeName = (string) config('uploader.local_upload_route', 'uploader.local');
        if (Route::has($routeName)) {
            return route($routeName);
        }

        return url('/api/uploads/local');
    }

    private function resolvePublicUrl(string $disk, string $key, ?string $customDomain): string
    {
        $cleanKey = ltrim(str_replace('\\', '/', $key), '/');

        if ($customDomain !== null && trim($customDomain) !== '') {
            return rtrim(trim($customDomain), '/').'/'.$cleanKey;
        }

        if ($disk === 'public') {
            return rtrim((string) config('filesystems.disks.public.url', rtrim((string) config('app.url'), '/').'/storage'), '/')
                .'/'.$cleanKey;
        }

        return $cleanKey;
    }
}
