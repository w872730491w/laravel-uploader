<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Lanyunit\FileSystem\Uploader\Contracts\UploadDriverInterface;
use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Data\PresignResult;
use Lanyunit\FileSystem\Uploader\Data\UploadResult;
use Lanyunit\FileSystem\Uploader\Drivers\AliyunOssDriver;
use Lanyunit\FileSystem\Uploader\Drivers\LocalDriver;
use Lanyunit\FileSystem\Uploader\Drivers\TencentCosDriver;
use Lanyunit\FileSystem\Uploader\Exceptions\UploaderException;

/**
 * 可扩展、Octane 安全的统一文件直传管理器（支持动态配置传入与自定义驱动扩展）。
 */
final class UploaderManager
{
    /** @var array<string, UploadDriverInterface> */
    private array $drivers = [];

    public function __construct(
        private readonly LocalDriver $localDriver = new LocalDriver,
        private readonly AliyunOssDriver $aliyunDriver = new AliyunOssDriver,
        private readonly TencentCosDriver $tencentDriver = new TencentCosDriver,
    ) {
        $this->extend($this->localDriver);
        $this->extend($this->aliyunDriver);
        $this->extend($this->tencentDriver);
    }

    /**
     * Register or override a storage upload driver.
     */
    public function extend(UploadDriverInterface $driver): self
    {
        $this->drivers[$driver->name()] = $driver;

        return $this;
    }

    /**
     * Validate metadata and generate a unified presigned upload descriptor.
     *
     * @param  array<string, mixed>  $config
     */
    public function presign(array $config, PresignRequest $request): PresignResult
    {
        $forbidden = $this->forbiddenExtensions();
        $extension = $this->extractSafeExtension($request->filename, $forbidden);
        $allowedExtensions = array_values(array_diff($request->allowedExtensions, $forbidden));

        if ($allowedExtensions === [] || ! in_array($extension, $allowedExtensions, true)) {
            throw new UploaderException("当前场景不允许上传 .{$extension} 类型文件", 422);
        }

        if ($request->size <= 0 || $request->size > $request->maxSizeBytes) {
            $maxMb = (int) ceil($request->maxSizeBytes / (1024 * 1024));

            throw new UploaderException("文件大小超出限制（最大允许 {$maxMb}MB）", 422);
        }

        $normalizedHash = $this->normalizeHash($request->hash);
        $dirPrefix = (string) ($config['dir_prefix'] ?? 'uploads/');
        if ($request->portal !== null) {
            if (preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $request->portal) !== 1 || ($request->uploaderId ?? 0) < 1) {
                throw new UploaderException('上传端标识或主体无效', 422);
            }

            $dirPrefix = rtrim($dirPrefix, '/')."/{$request->portal}/{$request->uploaderId}/";
        }

        $objectKey = $this->buildObjectKey(
            dirPrefix: $dirPrefix,
            scene: $request->scene,
            extension: $extension,
            hash: $normalizedHash,
        );

        $driverName = (string) ($config['driver'] ?? 'local');
        $driver = $this->drivers[$driverName] ?? null;
        if (! $driver instanceof UploadDriverInterface) {
            throw new UploaderException("不支持的存储驱动：{$driverName}", 400);
        }

        $sanitizedRequest = new PresignRequest(
            filename: $request->filename,
            size: $request->size,
            scene: $request->scene,
            maxSizeBytes: $request->maxSizeBytes,
            allowedExtensions: $allowedExtensions,
            allowedMimes: $request->allowedMimes,
            hash: $normalizedHash,
            uploaderId: $request->uploaderId,
            localUploadUrl: $request->localUploadUrl,
            portal: $request->portal,
        );

        return $driver->presign($config, $sanitizedRequest, $objectKey);
    }

    /**
     * Handle a signed local direct upload request.
     *
     * @param  array<string, mixed>  $config
     */
    public function receiveLocal(UploadedFile $file, string $ticket, array $config, ?string $portal = null): UploadResult
    {
        return $this->localDriver->receive($file, $ticket, $config, $this->forbiddenExtensions(), $portal);
    }

    /**
     * Verify an Aliyun OSS upload callback request with SSRF protection.
     *
     * @param  array<string, mixed>  $config
     */
    public function verifyAliyunCallback(Request $request, array $config): UploadResult
    {
        return $this->aliyunDriver->verifyCallback($request, $config);
    }

    /**
     * @return list<string>
     */
    private function forbiddenExtensions(): array
    {
        $configured = config('uploader.forbidden_extensions', [
            'php', 'phtml', 'phar', 'exe', 'sh', 'bat', 'cmd', 'ps1', 'dll', 'so',
        ]);

        return is_array($configured) ? array_values(array_map('strval', $configured)) : [];
    }

    /**
     * @param  list<string>  $forbidden
     */
    private function extractSafeExtension(string $filename, array $forbidden): string
    {
        $basename = basename(str_replace('\\', '/', trim($filename)));
        $extension = strtolower(pathinfo($basename, PATHINFO_EXTENSION));

        if ($extension === '' || preg_match('/^[a-z0-9]{1,12}$/', $extension) !== 1) {
            throw new UploaderException('文件名缺少合法扩展名', 422);
        }

        if (in_array($extension, $forbidden, true)) {
            throw new UploaderException("禁止上传 .{$extension} 类型文件", 422);
        }

        return $extension;
    }

    private function normalizeHash(?string $hash): ?string
    {
        if ($hash === null) {
            return null;
        }

        $trimmed = strtolower(trim($hash));

        return preg_match('/^[a-f0-9]{32,64}$/', $trimmed) === 1 ? $trimmed : null;
    }

    private function buildObjectKey(string $dirPrefix, string $scene, string $extension, ?string $hash): string
    {
        $prefix = trim(str_replace('\\', '/', $dirPrefix), '/');
        $cleanScene = trim(preg_replace('/[^a-zA-Z0-9_-]/', '', $scene) ?? 'file', '/');
        $cleanScene = $cleanScene !== '' ? $cleanScene : 'file';
        $base = $prefix !== '' ? "{$prefix}/{$cleanScene}" : $cleanScene;

        if ($hash !== null) {
            $shard = substr($hash, 0, 2);

            return "{$base}/{$shard}/{$hash}.{$extension}";
        }

        $datePath = now()->format('Y/m/d');
        $uuid = (string) Str::uuid7();

        return "{$base}/{$datePath}/{$uuid}.{$extension}";
    }
}
