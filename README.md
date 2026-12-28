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
