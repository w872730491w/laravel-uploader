<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Data;

/**
 * 统一文件上传完成结果值对象。
 */
final readonly class UploadResult
{
    public function __construct(
        public string $driver,
        public string $key,
        public string $url,
        public int $size,
        public string $mimeType,
        public string $originalName,
        public ?string $hash = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'driver' => $this->driver,
            'key' => $this->key,
            'url' => $this->url,
            'size' => $this->size,
            'mime_type' => $this->mimeType,
            'original_name' => $this->originalName,
            'hash' => $this->hash,
        ];
    }
}
