<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Data;

/**
 * 统一预签名请求值对象。
 */
final readonly class PresignRequest
{
    /**
     * @param  list<string>  $allowedExtensions
     * @param  list<string>  $allowedMimes
     */
    public function __construct(
        public string $filename,
        public int $size,
        public string $scene,
        public int $maxSizeBytes,
        public array $allowedExtensions,
        public array $allowedMimes,
        public ?string $hash = null,
        public ?int $uploaderId = null,
        public ?string $localUploadUrl = null,
        /** 由后端鉴权入口指定，启用后按端及上传主体分区。 */
        public ?string $portal = null,
    ) {}
}
