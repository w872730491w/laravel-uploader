<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Contracts;

use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Data\PresignResult;

interface UploadDriverInterface
{
    /**
     * Get the unique driver identifier (e.g. local, aliyun, tencent).
     */
    public function name(): string;

    /**
     * Issue a unified presigned direct-upload descriptor for the browser client.
     *
     * @param  array<string, mixed>  $config
     */
    public function presign(array $config, PresignRequest $request, string $objectKey): PresignResult;
}
