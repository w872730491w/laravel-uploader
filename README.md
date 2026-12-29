# lanyunit/laravel-uploader

零第三方云存储 SDK 依赖、Octane 安全的 Laravel 11/12/13 统一文件直传包，配套 `@lanyunit/uploader` 使用。

## 特性

- **统一协议**：本地存储（`local`）、阿里云 OSS V4（`aliyun`，`OSS4-HMAC-SHA256`）、腾讯云 COS V5（`tencent`，`PostObject sha1`）返回完全一致的表单直传描述结构。
- **高性能**：纯本地加密签名（零 STS 网络往返、零臃肿 Flysystem 包装依赖），支持基于 SHA-256 哈希的内容寻址与本地秒传（`already_exists: true`）。
- **安全加固**：
  - 本地直传使用加密短期 Ticket + 服务端锁定目标 `key` + `finfo` 真实 MIME 嗅探 + 危险可执行扩展名拦截，杜绝路径穿越与假后缀绕过。
  - 阿里云 OSS 回调严格校验公钥域名白名单（仅允许 `gosspublic.alicdn.com` 防 SSRF）并自动缓存公钥。
- **Octane 安全**：无请求级可变状态，无需重启/重载 Worker 即可随数据库动态配置实时生效。
- **可扩展**：支持 `Uploader::extend(UploadDriverInterface $driver)` 注册自定义驱动（如 S3 / R2 / 七牛云）。

## 平台、门店和用户端共用存储

在每个端的预签名路由上使用对应的登录鉴权。由后端选择端标识和已校验的主体 ID。例如门店员工登录后，先确认员工可操作当前门店，再用门店 ID 作为 `uploaderId`。不要从请求正文接收这两个值。

```php
use Lanyunit\FileSystem\Uploader\Data\PresignRequest;
use Lanyunit\FileSystem\Uploader\Facades\Uploader;

$result = Uploader::presign($config, new PresignRequest(
    filename: $filename,
    size: $size,
    scene: 'image',
    maxSizeBytes: 5 * 1024 * 1024,
    allowedExtensions: ['jpg', 'png'],
    allowedMimes: ['image/jpeg', 'image/png'],
    hash: $sha256,
    uploaderId: $store->id,
    localUploadUrl: route('store.uploads.local'),
    portal: 'store',
));

// 在门店本地直传接收接口中，使用该接口固定的端标识校验加密凭证。
$stored = Uploader::receiveLocal($file, $ticket, $config, portal: 'store');
```

- 设置 `portal` 后，对象路径为 `{dir_prefix}/{portal}/{uploaderId}/{scene}/…`。同名文件的哈希去重限于该目录。云端直传策略绑定完整对象键。本地凭证必须在相同端使用。
- 端标识以小写英文字母开头，最多 64 个字符，可含小写字母、数字、下划线和短横线。主体 ID 必须为正整数。
- 两处均省略 `portal` 时沿用旧目录与凭证格式。已有项目切换到分端目录后，旧文件地址仍然有效，新上传不会命中旧目录的秒传。
- 目录分区控制写入和去重。私有文件还应使用非公开存储和独立的读取授权。
