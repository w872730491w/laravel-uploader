<?php

declare(strict_types=1);

use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Exceptions\UploaderException;
use Lanyunit\FileSystem\Uploader\UploaderManager;

it('generates valid Tencent COS V5 PostObject policy and SHA-1 signature', function (): void {
    $manager = app(UploaderManager::class);
    $config = [
        'driver' => 'tencent',
        'dir_prefix' => 'weizhen/',
        'expire_time' => 1200,
        'tencent' => [
            'app_id' => '1250000000',
            'bucket' => 'wine-cos',
            'region' => 'ap-shanghai',
            'secret_id' => 'AKIDTestSecretId',
            'secret_key' => 'TestTencentSecretKey',
            'domain' => 'https://cos.example.com',
            'use_https' => true,
        ],
    ];

    $result = $manager->presign($config, new PresignRequest(
        filename: 'promo.mp4',
        size: 512000,
        scene: 'video',
        maxSizeBytes: 50 * 1024 * 1024,
        allowedExtensions: ['mp4'],
        allowedMimes: ['video/*'],
        uploaderId: 42,
        portal: 'store',
    ));

    expect($result->driver)->toBe('tencent')
        ->and($result->uploadUrl)->toBe('https://wine-cos-1250000000.cos.ap-shanghai.myqcloud.com/')
        ->and($result->url)->toBe('https://cos.example.com/'.$result->key)
        ->and($result->expectsCallbackResponse)->toBeFalse()
        ->and($result->fields['q-sign-algorithm'])->toBe('sha1')
        ->and($result->fields['q-ak'])->toBe('AKIDTestSecretId')
        ->and($result->fields['success_action_status'])->toBe('200');

    $policyJson = (string) base64_decode($result->fields['policy'], true);
    expect($result->key)->toStartWith('weizhen/store/42/video/')
        ->and(json_decode($policyJson, true)['conditions'])->toContain(['eq', '$key', $result->key]);
    $signKey = hash_hmac('sha1', $result->fields['q-key-time'], 'TestTencentSecretKey');
    $expectedSig = hash_hmac('sha1', sha1($policyJson), $signKey);

    expect($result->fields['q-signature'])->toBe($expectedSig);
});

it('does not duplicate app_id suffix when bucket already contains it', function (): void {
    $manager = app(UploaderManager::class);
    $result = $manager->presign([
        'driver' => 'tencent',
        'tencent' => [
            'app_id' => '1250000000',
            'bucket' => 'wine-cos-1250000000',
            'region' => 'ap-guangzhou',
            'secret_id' => 'AKIDTest',
            'secret_key' => 'SecretTest',
            'use_https' => false,
        ],
    ], new PresignRequest(
        filename: 'doc.pdf',
        size: 1024,
        scene: 'file',
        maxSizeBytes: 10 * 1024 * 1024,
        allowedExtensions: ['pdf'],
        allowedMimes: ['application/pdf'],
    ));

    expect($result->uploadUrl)->toBe('http://wine-cos-1250000000.cos.ap-guangzhou.myqcloud.com/')
        ->and($result->url)->toBe('http://wine-cos-1250000000.cos.ap-guangzhou.myqcloud.com/'.$result->key);
});

it('rejects incomplete Tencent COS configuration', function (): void {
    $manager = app(UploaderManager::class);

    expect(fn () => $manager->presign([
        'driver' => 'tencent',
        'tencent' => ['region' => 'ap-shanghai'],
    ], new PresignRequest(
        filename: 'a.jpg',
        size: 100,
        scene: 'image',
        maxSizeBytes: 1024 * 1024,
        allowedExtensions: ['jpg'],
        allowedMimes: ['image/*'],
    )))->toThrow(UploaderException::class, '腾讯云 COS 配置不完整');
});
