<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Facades;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use Lanyunit\FileSystem\Uploader\Contracts\UploadDriverInterface;
use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Data\PresignResult;
use Lanyunit\FileSystem\Uploader\Data\UploadResult;
use Lanyunit\FileSystem\Uploader\UploaderManager;

/**
 * @method static UploaderManager extend(UploadDriverInterface $driver)
 * @method static PresignResult presign(array<string, mixed> $config, PresignRequest $request)
 * @method static UploadResult receiveLocal(UploadedFile $file, string $ticket, array<string, mixed> $config, ?string $portal = null)
 * @method static UploadResult verifyAliyunCallback(Request $request, array<string, mixed> $config)
 *
 * @see UploaderManager
 */
class Uploader extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return UploaderManager::class;
    }
}
