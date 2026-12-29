# Changelog

All notable changes to `laravel-uploader` will be documented in this file.

## v2.1.0

- 预签名支持可选 `portal`，按端和主体 ID 分区。启用时，本地接收接口校验凭证所属端。
- 未提供 `local.disk` 时使用默认的 `public` 磁盘。

## v2.0.0

### Breaking Changes

- 最低要求升级至 PHP `^8.3` 与 Laravel `^11.0|^12.0|^13.0`。
- 移除重型云存储 SDK 依赖（`iidestiny/flysystem-oss`、`overtrue/flysystem-cos`、`qcloud_sts/qcloud-sts-sdk`）。
- 重构为统一预签名直传架构（`UploaderManager` / `UploadDriverInterface` / `PresignRequest` / `PresignResult` / `UploadResult`），统一本地、阿里云 OSS V4 与腾讯云 COS V5 的前端直传协议，配套 `@lanyunit/uploader` v3 使用。

### Features & Security

- **本地直传驱动**：签发加密短期 `ticket`，接收时强制 `finfo` 真实 MIME 嗅探、禁止可执行扩展名、防路径穿越，并支持 SHA-256 哈希校验与秒传检测（`already_exists`）。
- **阿里云 OSS V4 驱动**：原生 `OSS4-HMAC-SHA256` 表单签名；回调验签严格使用 `parse_url` 校验证书地址白名单（仅允许 `gosspublic.alicdn.com`，禁用重定向与异常端口/userinfo）防 SSRF，并缓存有效公钥。
- **腾讯云 COS V5 驱动**：原生 PostObject `sha1` 本地签名，零 STS 网络往返。
- **Octane 安全与可扩展性**：无请求级可变状态，支持运行时动态配置传入与 `Uploader::extend()` 自定义驱动扩展。
