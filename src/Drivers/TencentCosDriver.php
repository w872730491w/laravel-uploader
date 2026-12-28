<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Drivers;

use Lanyunit\FileSystem\Uploader\Contracts\UploadDriverInterface;
use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Data\PresignResult;
use Lanyunit\FileSystem\Uploader\Exceptions\UploaderException;
use Override;

/**
 * 腾讯云 COS V5 PostObject 表单直传驱动（纯本地签名、零 STS 网络往返、前端零 cos-js-sdk-v5 依赖）。
 */
final readonly class TencentCosDriver implements UploadDriverInterface
{
    #[Override]
    public function name(): string
    {
        return 'tencent';
    }

    #[Override]
    public function presign(array $config, PresignRequest $request, string $objectKey): PresignResult
    {
        $tencent = is_array($config['tencent'] ?? null) ? $config['tencent'] : [];
        $appId = trim((string) ($tencent['app_id'] ?? ''));
        $rawBucket = trim((string) ($tencent['bucket'] ?? ''));
        $region = trim((string) ($tencent['region'] ?? ''));
        $secretId = trim((string) ($tencent['secret_id'] ?? ''));
        $secretKey = trim((string) ($tencent['secret_key'] ?? ''));
        $useHttps = (bool) ($tencent['use_https'] ?? true);

        if ($rawBucket === '' || $region === '' || $secretId === '' || $secretKey === '') {
            throw new UploaderException('腾讯云 COS 配置不完整，请先完善上传配置', 400);
        }

        $fullBucket = ($appId !== '' && ! str_ends_with($rawBucket, '-'.$appId))
            ? "{$rawBucket}-{$appId}"
            : $rawBucket;

        $now = now('UTC');
        $expireSeconds = max(60, (int) ($config['expire_time'] ?? 1800));
        $expireAtTime = $now->copy()->addSeconds($expireSeconds);
        $keyTime = "{$now->getTimestamp()};{$expireAtTime->getTimestamp()}";

        $policy = [
            'expiration' => $expireAtTime->format('Y-m-d\TH:i:s\Z'),
            'conditions' => [
                ['q-sign-algorithm' => 'sha1'],
                ['q-ak' => $secretId],
                ['q-sign-time' => $keyTime],
                ['eq', '$key', $objectKey],
                ['content-length-range', 1, $request->maxSizeBytes],
            ],
        ];

        $policyJson = (string) json_encode($policy, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signKey = hash_hmac('sha1', $keyTime, $secretKey);
        $signature = hash_hmac('sha1', sha1($policyJson), $signKey);

        $scheme = $useHttps ? 'https' : 'http';
        $uploadHost = "{$scheme}://{$fullBucket}.cos.{$region}.myqcloud.com/";
        $publicHost = is_string($tencent['domain'] ?? null) && trim($tencent['domain']) !== ''
            ? rtrim(trim($tencent['domain']), '/')
            : rtrim($uploadHost, '/');

        return new PresignResult(
            driver: $this->name(),
            method: 'POST',
            uploadUrl: $uploadHost,
            fileField: 'file',
            headers: [],
            fields: [
                'key' => $objectKey,
                'policy' => base64_encode($policyJson),
                'q-sign-algorithm' => 'sha1',
                'q-ak' => $secretId,
                'q-key-time' => $keyTime,
                'q-signature' => $signature,
                'success_action_status' => '200',
            ],
            key: $objectKey,
            url: $publicHost.'/'.ltrim($objectKey, '/'),
            expireAt: $expireAtTime->getTimestamp(),
            maxSize: $request->maxSizeBytes,
            allowedExtensions: $request->allowedExtensions,
            alreadyExists: false,
            expectsCallbackResponse: false,
        );
    }
}
