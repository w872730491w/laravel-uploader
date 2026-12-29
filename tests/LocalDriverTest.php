<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Exceptions\UploaderException;
use Lanyunit\FileSystem\Uploader\UploaderManager;

beforeEach(function (): void {
    Storage::fake('public');
});

it('isolates object keys, deduplication and ticket acceptance by portal', function (): void {
    $manager = app(UploaderManager::class);
    $file = UploadedFile::fake()->image('badge.png');
    $config = ['dir_prefix' => 'media'];
    $presign = fn (?string $portal, ?int $owner = 7) => $manager->presign($config, new PresignRequest(
        filename: 'badge.png',
        size: (int) $file->getSize(),
        scene: 'image',
        maxSizeBytes: 1048576,
        allowedExtensions: ['png'],
        allowedMimes: ['image/png'],
        hash: hash_file('sha256', (string) $file->getRealPath()),
        uploaderId: $owner,
        localUploadUrl: 'https://assets.example.com/upload',
        portal: $portal,
    ));

    $store = $presign('store');
    expect($store->key)->toStartWith('media/store/7/image/');
    foreach (['user', 'platform', null] as $portal) {
        expect(fn () => $manager->receiveLocal($file, $store->fields['ticket'], $config, $portal))
            ->toThrow(UploaderException::class, '上传凭证与当前端不匹配');
    }
    expect(fn () => $manager->receiveLocal($file, $presign(null)->fields['ticket'], $config, 'store'))
        ->toThrow(UploaderException::class, '上传凭证与当前端不匹配');
    Storage::disk('public')->assertMissing($store->key);

    $manager->receiveLocal($file, $store->fields['ticket'], $config, 'store');
    Storage::disk('public')->assertExists($store->key);
    expect($presign('store')->alreadyExists)->toBeTrue()
        ->and($presign('store', 8)->alreadyExists)->toBeFalse()
        ->and($presign('user')->alreadyExists)->toBeFalse()
        ->and($presign('platform')->alreadyExists)->toBeFalse()
        ->and(fn () => $presign('../store'))->toThrow(UploaderException::class, '上传端标识或主体无效')
        ->and(fn () => $presign('user', null))->toThrow(UploaderException::class, '上传端标识或主体无效');
});

it('issues a signed ticket and stores a valid local upload', function (): void {
    $manager = app(UploaderManager::class);
    $config = [
        'driver' => 'local',
        'dir_prefix' => 'uploads/',
        'expire_time' => 600,
        'local' => [
            'disk' => 'public',
            'domain' => 'https://cdn.example.com',
        ],
    ];

    $file = UploadedFile::fake()->image('banner.png', 120, 80);
    $hash = hash_file('sha256', (string) $file->getRealPath());

    $presign = $manager->presign($config, new PresignRequest(
        filename: 'banner.png',
        size: (int) $file->getSize(),
        scene: 'image',
        maxSizeBytes: 5 * 1024 * 1024,
        allowedExtensions: ['png', 'jpg'],
        allowedMimes: ['image/*'],
        hash: $hash,
        uploaderId: 42,
        localUploadUrl: 'https://api.example.com/api/uploads/local',
    ));

    expect($presign->driver)->toBe('local')
        ->and($presign->uploadUrl)->toBe('https://api.example.com/api/uploads/local')
        ->and($presign->alreadyExists)->toBeFalse()
        ->and($presign->expectsCallbackResponse)->toBeTrue()
        ->and($presign->fields)->toHaveKey('ticket')
        ->and($presign->key)->toStartWith('uploads/image/'.substr((string) $hash, 0, 2).'/'.$hash.'.png');

    $stored = $manager->receiveLocal($file, $presign->fields['ticket'], $config);

    expect($stored->driver)->toBe('local')
        ->and($stored->key)->toBe($presign->key)
        ->and($stored->url)->toBe('https://cdn.example.com/'.$presign->key)
        ->and($stored->mimeType)->toBe('image/png')
        ->and($stored->hash)->toBe($hash);

    Storage::disk('public')->assertExists($stored->key);

    $secondPresign = $manager->presign($config, new PresignRequest(
        filename: 'banner.png',
        size: (int) $file->getSize(),
        scene: 'image',
        maxSizeBytes: 5 * 1024 * 1024,
        allowedExtensions: ['png', 'jpg'],
        allowedMimes: ['image/*'],
        hash: $hash,
    ));

    expect($secondPresign->alreadyExists)->toBeTrue();
});

it('rejects a spoofed php script disguised with a jpg extension using real finfo inspection', function (): void {
    $manager = app(UploaderManager::class);
    $config = [
        'driver' => 'local',
        'dir_prefix' => 'uploads/',
        'expire_time' => 600,
        'local' => ['disk' => 'public'],
    ];

    $spoofed = UploadedFile::fake()->createWithContent('avatar.jpg', '<?php system($_GET["cmd"]); ?>');

    $presign = $manager->presign($config, new PresignRequest(
        filename: 'avatar.jpg',
        size: (int) $spoofed->getSize(),
        scene: 'avatar',
        maxSizeBytes: 2 * 1024 * 1024,
        allowedExtensions: ['jpg', 'png'],
        allowedMimes: ['image/*'],
    ));

    expect(fn () => $manager->receiveLocal($spoofed, $presign->fields['ticket'], $config))
        ->toThrow(UploaderException::class);

    Storage::disk('public')->assertMissing($presign->key);
});

it('rejects expired, tampered, hash-mismatched, and path-traversal local tickets', function (): void {
    $manager = app(UploaderManager::class);
    $config = [
        'driver' => 'local',
        'dir_prefix' => 'uploads/',
        'expire_time' => 60,
        'local' => ['disk' => 'public'],
    ];

    $file = UploadedFile::fake()->image('photo.jpg', 50, 50);

    expect(fn () => $manager->receiveLocal($file, 'not-a-valid-ticket', $config))
        ->toThrow(UploaderException::class, '无效的上传凭证');

    $expiredTicket = Crypt::encryptString((string) json_encode([
        'driver' => 'local',
        'disk' => 'public',
        'key' => 'uploads/image/test.jpg',
        'max_size' => 1024 * 1024,
        'allowed_extensions' => ['jpg'],
        'allowed_mimes' => ['image/*'],
        'expire_at' => Carbon::now()->subSeconds(10)->getTimestamp(),
        'uploader_id' => null,
        'expected_hash' => null,
    ], JSON_THROW_ON_ERROR));

    expect(fn () => $manager->receiveLocal($file, $expiredTicket, $config))
        ->toThrow(UploaderException::class, '上传凭证已过期');

    $traversalTicket = Crypt::encryptString((string) json_encode([
        'driver' => 'local',
        'disk' => 'public',
        'key' => 'uploads/../../evil.jpg',
        'max_size' => 1024 * 1024,
        'allowed_extensions' => ['jpg'],
        'allowed_mimes' => ['image/*'],
        'expire_at' => Carbon::now()->addMinutes(5)->getTimestamp(),
        'uploader_id' => null,
        'expected_hash' => null,
    ], JSON_THROW_ON_ERROR));

    expect(fn () => $manager->receiveLocal($file, $traversalTicket, $config))
        ->toThrow(UploaderException::class, '非法的上传目标路径');

    $wrongHashPresign = $manager->presign($config, new PresignRequest(
        filename: 'photo.jpg',
        size: (int) $file->getSize(),
        scene: 'image',
        maxSizeBytes: 1024 * 1024,
        allowedExtensions: ['jpg'],
        allowedMimes: ['image/*'],
        hash: str_repeat('a', 64),
    ));

    expect(fn () => $manager->receiveLocal($file, $wrongHashPresign->fields['ticket'], $config))
        ->toThrow(UploaderException::class, '文件哈希校验不通过');
});
