<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Data;

/**
 * 统一文件直传预签名结果值对象（Local / Aliyun OSS / Tencent COS 协议完全一致）。
 */
final readonly class PresignResult
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $fields
     * @param  list<string>  $allowedExtensions
     */
    public function __construct(
        public string $driver,
        public string $method,
        public string $uploadUrl,
        public string $fileField,
        public array $headers,
        public array $fields,
        public string $key,
        public string $url,
        public int $expireAt,
        public int $maxSize,
        public array $allowedExtensions,
        public bool $alreadyExists = false,
        public bool $expectsCallbackResponse = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'driver' => $this->driver,
            'method' => $this->method,
            'upload_url' => $this->uploadUrl,
            'file_field' => $this->fileField,
            'headers' => $this->headers,
            'fields' => $this->fields,
            'key' => $this->key,
            'url' => $this->url,
            'expire_at' => $this->expireAt,
            'max_size' => $this->maxSize,
            'allowed_extensions' => $this->allowedExtensions,
            'already_exists' => $this->alreadyExists,
            'expects_callback_response' => $this->expectsCallbackResponse,
        ];
    }
}
