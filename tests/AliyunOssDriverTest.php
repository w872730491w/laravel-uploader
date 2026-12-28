<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Exceptions\UploaderException;
use Lanyunit\FileSystem\Uploader\UploaderManager;

it('generates valid Aliyun OSS V4 presigned policy and HMAC-SHA256 signature', function (): void {
    $manager = app(UploaderManager::class);
    $config = [
        'driver' => 'aliyun',
        'dir_prefix' => 'weizhen/',
        'expire_time' => 900,
        'callback_url' => 'https://api.example.com/api/callbacks/upload/aliyun',
        'aliyun' => [
            'bucket' => 'wine-assets',
            'endpoint' => 'oss-cn-hangzhou.aliyuncs.com',
            'region' => 'cn-hangzhou',
            'access_key_id' => 'LTAI5tTestKeyId',
            'access_key_secret' => 'TestSecretKeyForSigning123456',
            'domain' => 'https://img.example.com',
            'is_cname' => false,
            'forbid_overwrite' => true,
            'success_action_status' => 200,
        ],
    ];

    $result = $manager->presign($config, new PresignRequest(
        filename: 'bottle.webp',
        size: 102400,
        scene: 'image',
        maxSizeBytes: 5 * 1024 * 1024,
        allowedExtensions: ['webp', 'jpg'],
        allowedMimes: ['image/*'],
    ));

    expect($result->driver)->toBe('aliyun')
        ->and($result->uploadUrl)->toBe('https://wine-assets.oss-cn-hangzhou.aliyuncs.com/')
        ->and($result->url)->toBe('https://img.example.com/'.$result->key)
        ->and($result->expectsCallbackResponse)->toBeTrue()
        ->and($result->fields['x-oss-signature-version'])->toBe('OSS4-HMAC-SHA256')
        ->and($result->fields['x-oss-forbid-overwrite'])->toBe('true')
        ->and($result->fields['success_action_status'])->toBe('200')
        ->and($result->fields)->toHaveKeys(['key', 'policy', 'x-oss-credential', 'x-oss-date', 'x-oss-signature', 'callback']);

    // Independently recompute V4 signature to verify mathematical correctness
    $date = substr($result->fields['x-oss-date'], 0, 8);
    $dateKey = hash_hmac('sha256', $date, 'aliyun_v4TestSecretKeyForSigning123456', true);
    $regionKey = hash_hmac('sha256', 'cn-hangzhou', $dateKey, true);
    $serviceKey = hash_hmac('sha256', 'oss', $regionKey, true);
    $signingKey = hash_hmac('sha256', 'aliyun_v4_request', $serviceKey, true);
    $expectedSig = hash_hmac('sha256', $result->fields['policy'], $signingKey);

    expect($result->fields['x-oss-signature'])->toBe($expectedSig);

    $decodedPolicy = json_decode((string) base64_decode($result->fields['policy'], true), true, 16, JSON_THROW_ON_ERROR);
    expect($decodedPolicy['conditions'])->toContain(['bucket' => 'wine-assets'])
        ->and($decodedPolicy['conditions'])->toContain(['eq', '$key', $result->key])
        ->and($decodedPolicy['conditions'])->toContain(['content-length-range', 1, 5 * 1024 * 1024]);
});

it('blocks SSRF attempts via untrusted x-oss-pub-key-url headers', function (string $evilUrl): void {
    Http::fake();

    $manager = app(UploaderManager::class);
    $request = Request::create('/api/callbacks/upload/aliyun', 'POST', [], [], [], [
        'HTTP_AUTHORIZATION' => base64_encode('fake-sig'),
        'HTTP_X_OSS_PUB_KEY_URL' => base64_encode($evilUrl),
    ], 'filename=uploads/image/a.jpg&size=100&mimeType=image/jpeg');

    expect(fn () => $manager->verifyAliyunCallback($request, ['driver' => 'aliyun']))
        ->toThrow(UploaderException::class, '非法的 OSS 公钥地址');

    Http::assertNothingSent();
})->with([
    'aws metadata' => ['http://169.254.169.254/latest/meta-data/'],
    'evil subdomain' => ['https://gosspublic.alicdn.com.evil.com/callback_pub_key_v1.pem'],
    'userinfo bypass' => ['https://gosspublic.alicdn.com@evil.com/key.pem'],
    'custom port' => ['https://gosspublic.alicdn.com:8443/callback_pub_key_v1.pem'],
]);

it('verifies a genuine RSA-signed Aliyun OSS callback and caches the public key', function (): void {
    $keyPair = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    if ($keyPair === false) {
        $tmpConfig = tempnam(sys_get_temp_dir(), 'oss_openssl_');
        if ($tmpConfig !== false) {
            file_put_contents($tmpConfig, "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n");
            $keyPair = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'config' => $tmpConfig,
            ]);
            @unlink($tmpConfig);
        }
    }

    expect($keyPair)->not->toBeFalse();

    $details = openssl_pkey_get_details($keyPair);
    $publicKeyPem = (string) ($details['key'] ?? '');

    $pubKeyUrl = 'https://gosspublic.alicdn.com/callback_pub_key_v1.pem';
    Http::fake([
        $pubKeyUrl => Http::response($publicKeyPem, 200),
    ]);

    $body = 'filename=weizhen/image/test.jpg&size=20480&mimeType=image/jpeg&etag="abc123"';
    $uri = '/api/callbacks/upload/aliyun?scene=image';
    $authString = "/api/callbacks/upload/aliyun?scene=image\n{$body}";

    $signature = '';
    openssl_sign($authString, $signature, $keyPair, OPENSSL_ALGO_MD5);

    $config = [
        'driver' => 'aliyun',
        'aliyun' => [
            'bucket' => 'wine-assets',
            'endpoint' => 'oss-cn-hangzhou.aliyuncs.com',
            'domain' => 'https://cdn.example.com',
        ],
    ];

    $request = Request::create($uri, 'POST', [], [], [], [
        'HTTP_AUTHORIZATION' => base64_encode($signature),
        'HTTP_X_OSS_PUB_KEY_URL' => base64_encode($pubKeyUrl),
    ], $body);

    $manager = app(UploaderManager::class);
    $result = $manager->verifyAliyunCallback($request, $config);

    expect($result->driver)->toBe('aliyun')
        ->and($result->key)->toBe('weizhen/image/test.jpg')
        ->and($result->url)->toBe('https://cdn.example.com/weizhen/image/test.jpg')
        ->and($result->size)->toBe(20480)
        ->and($result->mimeType)->toBe('image/jpeg')
        ->and($result->hash)->toBe('abc123');

    // Second call hits cache instead of refetching the public key
    $manager->verifyAliyunCallback($request, $config);
    Http::assertSentCount(1);

    // Tampered body fails signature check
    $tampered = Request::create($uri, 'POST', [], [], [], [
        'HTTP_AUTHORIZATION' => base64_encode($signature),
        'HTTP_X_OSS_PUB_KEY_URL' => base64_encode($pubKeyUrl),
    ], 'filename=weizhen/image/evil.jpg&size=20480&mimeType=image/jpeg');

    expect(fn () => $manager->verifyAliyunCallback($tampered, $config))
        ->toThrow(UploaderException::class, 'OSS 回调签名验证失败');
});

it('rejects incomplete Aliyun OSS configuration', function (): void {
    $manager = app(UploaderManager::class);

    expect(fn () => $manager->presign([
        'driver' => 'aliyun',
        'aliyun' => ['bucket' => 'only-bucket'],
    ], new PresignRequest(
        filename: 'a.jpg',
        size: 100,
        scene: 'image',
        maxSizeBytes: 1024 * 1024,
        allowedExtensions: ['jpg'],
        allowedMimes: ['image/*'],
    )))->toThrow(UploaderException::class, '阿里云 OSS 配置不完整');
});
