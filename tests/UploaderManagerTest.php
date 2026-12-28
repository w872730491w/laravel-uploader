<?php

declare(strict_types=1);

use Lanyunit\FileSystem\Uploader\Contracts\UploadDriverInterface;
use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Data\PresignResult;
use Lanyunit\FileSystem\Uploader\Exceptions\UploaderException;
use Lanyunit\FileSystem\Uploader\Facades\Uploader;

it('rejects forbidden executable extensions even if included in allowedExtensions', function (string $filename): void {
    expect(fn () => Uploader::presign(['driver' => 'local'], new PresignRequest(
        filename: $filename,
        size: 100,
        scene: 'file',
        maxSizeBytes: 1024 * 1024,
        allowedExtensions: ['php', 'phtml', 'sh', 'exe'],
        allowedMimes: ['*'],
    )))->toThrow(UploaderException::class, '禁止上传');
})->with(['shell.php', 'index.phtml', 'run.sh', 'payload.EXE']);

it('rejects files without extension, disallowed extensions, or oversized payloads', function (): void {
    expect(fn () => Uploader::presign(['driver' => 'local'], new PresignRequest(
        filename: 'README',
        size: 100,
        scene: 'file',
        maxSizeBytes: 1024 * 1024,
        allowedExtensions: ['txt'],
        allowedMimes: ['text/plain'],
    )))->toThrow(UploaderException::class, '文件名缺少合法扩展名');

    expect(fn () => Uploader::presign(['driver' => 'local'], new PresignRequest(
        filename: 'archive.zip',
        size: 100,
        scene: 'image',
        maxSizeBytes: 1024 * 1024,
        allowedExtensions: ['jpg', 'png'],
        allowedMimes: ['image/*'],
    )))->toThrow(UploaderException::class, '当前场景不允许上传 .zip 类型文件');

    expect(fn () => Uploader::presign(['driver' => 'local'], new PresignRequest(
        filename: 'huge.jpg',
        size: 10 * 1024 * 1024,
        scene: 'image',
        maxSizeBytes: 2 * 1024 * 1024,
        allowedExtensions: ['jpg'],
        allowedMimes: ['image/*'],
    )))->toThrow(UploaderException::class, '文件大小超出限制');
});

it('supports extending custom drivers and rejects unknown driver names', function (): void {
    Uploader::extend(new class implements UploadDriverInterface
    {
        public function name(): string
        {
            return 'r2';
        }

        public function presign(array $config, PresignRequest $request, string $objectKey): PresignResult
        {
            return new PresignResult(
                driver: 'r2',
                method: 'PUT',
                uploadUrl: 'https://r2.example.com/'.$objectKey,
                fileField: 'file',
                headers: ['Content-Type' => 'application/octet-stream'],
                fields: [],
                key: $objectKey,
                url: 'https://cdn.r2.example.com/'.$objectKey,
                expireAt: time() + 600,
                maxSize: $request->maxSizeBytes,
                allowedExtensions: $request->allowedExtensions,
            );
        }
    });

    $result = Uploader::presign([
        'driver' => 'r2',
        'dir_prefix' => 'assets/',
    ], new PresignRequest(
        filename: 'logo.svg',
        size: 512,
        scene: 'image',
        maxSizeBytes: 1024 * 1024,
        allowedExtensions: ['svg'],
        allowedMimes: ['image/svg+xml'],
    ));

    expect($result->driver)->toBe('r2')
        ->and($result->method)->toBe('PUT')
        ->and($result->toArray())->toMatchArray([
            'driver' => 'r2',
            'method' => 'PUT',
            'file_field' => 'file',
            'already_exists' => false,
            'expects_callback_response' => false,
        ]);

    expect(fn () => Uploader::presign(['driver' => 'unknown'], new PresignRequest(
        filename: 'logo.svg',
        size: 512,
        scene: 'image',
        maxSizeBytes: 1024 * 1024,
        allowedExtensions: ['svg'],
        allowedMimes: ['image/svg+xml'],
    )))->toThrow(UploaderException::class, '不支持的存储驱动：unknown');
});
