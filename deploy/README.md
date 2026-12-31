# HTTPS qualification environment

For synthetic data only. One isolated instance per organization. Never mount the checkout as a static web root or run a second public PHP server. Use a dedicated loopback host, not a shared origin.

1. Follow the root README **on this checkout**, skipping the alpha checkout and HTTP server. Set APP_URL=https://127.0.0.1:18764 before CLI installation. Verify SESSION_COOKIE_SECURE is 1. Use an empty private MariaDB instance and a unique admin password. Run migrations and the optional demo seed. Existing JWTs are invalid after migration.
2. Use a dedicated non-root PHP-FPM service. Give it read-only source/config and write access only to application data (uploads, logs and private temporary directories). Adapt the pool account and socket group for the local OS. Caddy must be able to connect to the socket; do not make it world writable. Use 64-bit PHP and install ffmpeg and ffprobe in PATH.
3. Provide a certificate valid for 127.0.0.1 and a restricted key outside the checkout. With NX_CERT and NX_KEY set to absolute paths, run in two terminals at the checkout root using the same private runtime directory:

```sh
export NX_SOCKET=/run/nexsuite/php.sock
php-fpm -F -y deploy/fpm.conf
```

```sh
export NX_SITE=https://127.0.0.1:18764 NX_BIND=127.0.0.1
export NX_ROOT="$PWD" NX_FPM=unix//run/nexsuite/php.sock
caddy validate --config deploy/Caddyfile
caddy run --config deploy/Caddyfile
```

4. Confirm root loads, login succeeds and requests for configuration and SQL return 404. All requests go through the front controller. Keep the 8 MiB payload below PHP and proxy limits. Large files require the chunked uploader. Monitor free space, FPM queue, error counts, login throttling, transfer time and unfinished uploads. Do not log tokens, query strings or share URLs.
5. Before upgrades stop traffic and background writers. Take a consistent MariaDB dump and an encrypted snapshot of uploads, configuration, installed.lock and the matching revision. Restore to a separate instance, **repoint configuration before startup**, invalidate restored app_sessions and rotate secrets. Compare table and row counts and file checksums, verify login, permissions and playback. Roll back the entire set together. Never use the demo seeder on restored data.

## 日本語

架空データ専用のHTTPS検証環境です。通常の静的配信は禁止です。上記のループバックURLをインストール時に指定し、専用ユーザー・専用DBで実行してください。更新前には書き込みを止め、DB、アップロード、設定、インストールロック、コードを同じ時点で保全します。復旧先のDB接続先を切り替え、セッション失効と秘密情報の更新後に権限と動画再生を確認します。正式運用前の未検証項目は [検証記録](../docs/validation.md) を参照してください。

## Optional isolated codec profile

For the Ubuntu 22.04 CI profile install bubblewrap and ffmpeg and verify both commands in the media CI job as the PHP worker account. Set `define('MEDIA_SANDBOX', true);` in the private configuration to run Media.php proxy encoding and duration probing through deploy/media-worker.sh. No fallback to unrestricted conversion is attempted in this mode. Test with the actual host policy before enabling. Ubuntu 24.04 runner policy blocked namespace creation in our test; do not weaken host protections. Keep secrets out of /usr. This is not isolation for OCR, speech recognition or other external commands.

Set MEDIA_RESERVE_BYTES for chunk receipt and assembly (default 256 MiB). The check does not reserve space atomically. Budget for concurrent parts, outputs and proxies. Share links grant one hour of project-scoped access to registered media via HttpOnly cookies. Reload the valid share to renew. Each new request checks revocation, expiry, publication and approval; already delivered bytes cannot be revoked.
