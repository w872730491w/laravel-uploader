<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Drivers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Lanyunit\FileSystem\Uploader\Contracts\UploadDriverInterface;
use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Data\PresignResult;
use Lanyunit\FileSystem\Uploader\Data\UploadResult;
use Lanyunit\FileSystem\Uploader\Exceptions\UploaderException;
use Override;

/**
 * 阿里云 OSS V4（OSS4-HMAC-SHA256）直传驱动：零第三方 SDK 依赖 + 防 SSRF 缓存公钥验签。
 */
final readonly class AliyunOssDriver implements UploadDriverInterface
{
    private const string SIGNATURE_VERSION = 'OSS4-HMAC-SHA256';

    private const string PUBKEY_ALLOWED_HOST = 'gosspublic.alicdn.com';

    #[Override]
    public function name(): string
    {
        return 'aliyun';
    }

    #[Override]
    public function presign(array $config, PresignRequest $request, string $objectKey): PresignResult
    {
        $aliyun = is_array($config['aliyun'] ?? null) ? $config['aliyun'] : [];
        $bucket = trim((string) ($aliyun['bucket'] ?? ''));
        $endpoint = trim((string) ($aliyun['endpoint'] ?? ''));
        $region = trim((string) ($aliyun['region'] ?? ''));
        $accessKeyId = trim((string) ($aliyun['access_key_id'] ?? ''));
        $accessKeySecret = trim((string) ($aliyun['access_key_secret'] ?? ''));

        if ($bucket === '' || $endpoint === '' || $region === '' || $accessKeyId === '' || $accessKeySecret === '') {
            throw new UploaderException('阿里云 OSS 配置不完整，请先完善上传配置', 400);
        }

        $now = now('UTC');
        $expireSeconds = max(60, (int) ($config['expire_time'] ?? 1800));
        $expireAtTime = $now->copy()->addSeconds($expireSeconds);
        $date = $now->format('Ymd');
        $ossDate = $now->format('Ymd\THis\Z');
        $credential = "{$accessKeyId}/{$date}/{$region}/oss/aliyun_v4_request";
        $successStatus = (string) ((int) ($aliyun['success_action_status'] ?? 200));
        $forbidOverwrite = (bool) ($aliyun['forbid_overwrite'] ?? true) ? 'true' : 'false';

        $policy = [
            'expiration' => $expireAtTime->format('Y-m-d\TH:i:s.000\Z'),
            'conditions' => [
                ['bucket' => $bucket],
                ['eq', '$key', $objectKey],
                ['content-length-range', 1, $request->maxSizeBytes],
                ['x-oss-signature-version' => self::SIGNATURE_VERSION],
                ['x-oss-credential' => $credential],
                ['x-oss-date' => $ossDate],
                ['x-oss-forbid-overwrite' => $forbidOverwrite],
                ['success_action_status' => $successStatus],
            ],
        ];

        $policyBase64 = base64_encode((string) json_encode($policy, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $dateKey = hash_hmac('sha256', $date, 'aliyun_v4'.$accessKeySecret, true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', 'oss', $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aliyun_v4_request', $serviceKey, true);
        $signature = hash_hmac('sha256', $policyBase64, $signingKey);

        $fields = [
            'key' => $objectKey,
            'policy' => $policyBase64,
            'x-oss-signature-version' => self::SIGNATURE_VERSION,
            'x-oss-credential' => $credential,
            'x-oss-date' => $ossDate,
            'x-oss-signature' => $signature,
            'success_action_status' => $successStatus,
            'x-oss-forbid-overwrite' => $forbidOverwrite,
        ];

        $callbackUrl = is_string($config['callback_url'] ?? null) ? trim($config['callback_url']) : '';
        $hasCallback = $callbackUrl !== '';
        if ($hasCallback) {
            $callbackPayload = [
                'callbackUrl' => $callbackUrl,
                'callbackBody' => 'filename=${object}&size=${size}&mimeType=${mimeType}&etag=${etag}',
                'callbackBodyType' => 'application/x-www-form-urlencoded',
            ];
            $fields['callback'] = base64_encode((string) json_encode($callbackPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        $uploadHost = $this->resolveUploadHost($bucket, $endpoint, (bool) ($aliyun['is_cname'] ?? false));
        $publicHost = is_string($aliyun['domain'] ?? null) && trim($aliyun['domain']) !== ''
            ? rtrim(trim($aliyun['domain']), '/')
            : rtrim($uploadHost, '/');

        return new PresignResult(
            driver: $this->name(),
            method: 'POST',
            uploadUrl: $uploadHost,
            fileField: 'file',
            headers: [],
            fields: $fields,
            key: $objectKey,
            url: $publicHost.'/'.ltrim($objectKey, '/'),
            expireAt: $expireAtTime->getTimestamp(),
            maxSize: $request->maxSizeBytes,
            allowedExtensions: $request->allowedExtensions,
            alreadyExists: false,
            expectsCallbackResponse: $hasCallback,
        );
    }

    /**
     * Verify an Aliyun OSS upload callback request with strict SSRF host allowlisting and cached public keys.
     *
     * @param  array<string, mixed>  $config
     */
    public function verifyCallback(Request $request, array $config): UploadResult
    {
        $authorizationHeader = (string) $request->header('authorization', '');
        $pubKeyUrlHeader = (string) $request->header('x-oss-pub-key-url', '');

        if ($authorizationHeader === '' || $pubKeyUrlHeader === '') {
            throw new UploaderException('缺少 OSS 回调签名请求头', 401);
        }

        $authorization = base64_decode($authorizationHeader, true);
        $pubKeyUrl = base64_decode($pubKeyUrlHeader, true);

        if ($authorization === false || $pubKeyUrl === false || ! $this->isTrustedPubKeyUrl($pubKeyUrl)) {
            throw new UploaderException('非法的 OSS 公钥地址', 401);
        }

        $cacheKey = 'lanyunit_uploader:oss_pubkey:'.sha1($pubKeyUrl);
        $pubKey = Cache::get($cacheKey);

        if (! is_string($pubKey) || trim($pubKey) === '') {
            $response = Http::withoutRedirecting()->timeout(5)->get($pubKeyUrl);
            $pubKey = $response->successful() ? $response->body() : null;

            if (is_string($pubKey) && trim($pubKey) !== '') {
                Cache::put($cacheKey, $pubKey, 86400);
            }
        }

        if (! is_string($pubKey) || trim($pubKey) === '') {
            throw new UploaderException('获取 OSS 回调公钥失败', 401);
        }

        $body = $request->getContent();
        $uri = $request->getRequestUri();
        $queryPos = strpos($uri, '?');
        $authString = $queryPos === false
            ? urldecode($uri)."\n".$body
            : urldecode(substr($uri, 0, $queryPos)).substr($uri, $queryPos)."\n".$body;

        if (openssl_verify($authString, $authorization, $pubKey, OPENSSL_ALGO_MD5) !== 1) {
            throw new UploaderException('OSS 回调签名验证失败', 401);
        }

        parse_str($body, $parsed);

        $key = ltrim((string) ($parsed['filename'] ?? ''), '/');
        if ($key === '') {
            throw new UploaderException('OSS 回调缺少文件对象路径', 400);
        }

        $aliyun = is_array($config['aliyun'] ?? null) ? $config['aliyun'] : [];
        $bucket = trim((string) ($aliyun['bucket'] ?? ''));
        $endpoint = trim((string) ($aliyun['endpoint'] ?? ''));
        $uploadHost = $this->resolveUploadHost($bucket, $endpoint, (bool) ($aliyun['is_cname'] ?? false));
        $publicHost = is_string($aliyun['domain'] ?? null) && trim($aliyun['domain']) !== ''
            ? rtrim(trim($aliyun['domain']), '/')
            : rtrim($uploadHost, '/');

        return new UploadResult(
            driver: $this->name(),
            key: $key,
            url: $publicHost.'/'.$key,
            size: max(0, (int) ($parsed['size'] ?? 0)),
            mimeType: (string) ($parsed['mimeType'] ?? 'application/octet-stream'),
            originalName: basename($key),
            hash: is_string($parsed['etag'] ?? null) ? trim($parsed['etag'], '"') : null,
        );
    }

    private function isTrustedPubKeyUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        return in_array($scheme, ['http', 'https'], true)
            && $host === self::PUBKEY_ALLOWED_HOST
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['port']);
    }

    private function resolveUploadHost(string $bucket, string $endpoint, bool $isCname): string
    {
        $cleanEndpoint = preg_replace('#^https?://#i', '', rtrim($endpoint, '/')) ?? $endpoint;
        $host = $isCname ? $cleanEndpoint : "{$bucket}.{$cleanEndpoint}";

        return "https://{$host}/";
    }
}
