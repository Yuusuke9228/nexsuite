# Release validation: development branch

**Not a production release.** The development branch also has a [loopback HTTPS staging profile](../deploy/README.md). Do not apply these results to the alpha tag.

## HTTPS staging results

Caddy to PHP-FPM, private MariaDB, synthetic data. Run the tests below separately on an isolated seeded installation with DISPOSABLE_DB=yes, NX_TLS=yes, NODE_EXTRA_CA_CERTS pointing to the test CA and DEMO_PASSWORD injected privately.

- node tests/acceptance.js: 100 HTTP checks on a reused isolated instance (one extra on fresh seed), including department CSV import, approval, blocking pending shares, learning assignment, two-item skill progress bulk save, OJT task progress readback and logout revocation.
- node tests/screens.js chromium and node tests/screens.js webkit: navigation, dashboard separation, saving and reopening manual details and Japanese/ASCII knowledge drafts. WebKit used a narrow viewport, not physical hardware. CI also runs the screen test on Firefox over loopback HTTP.
- CHROME_CHANNEL=chrome node tests/media-browser.js /path/to/test.mp4: 2,399,786,960 bytes, 1,200 seconds, interrupted after three chunks, resumed with 287 total acknowledged requests, SHA-256 matched, anonymous 404, authenticated 206 and Chrome decoded at 1190.0201 seconds.
- node tests/integrations.js /path/to/speech.mp4: local faster-whisper recognized “Inspect the package. Check the label. Record the result.” Tesseract indexed a synthetic PNG found by a word absent from its parent article. Requires server-configured local tools, English language data and Chrome. Also checked four nonpublic file paths.
- Restored a disposable dump into a second schema (61 tables in each), checked subtitle and OCR records, and compared extracted uploads recursively. Not a full disaster recovery exercise.

## Concurrent and recovery trials

- Pass two distinct 1200 s files to tests/media-browser.js together. The first concurrent test used 2,399,786,960 and 2,399,786,990 bytes (second file remuxed with title metadata). Both resumed after three parts, matched SHA-256 and decoded at 1190.021 and 1190.0281 s. Initial Node harness needed manual termination after assertions. The harness now detaches video sources before closing browsers. Two low-bitrate 1200 s fixtures completed with exit code zero. Detaching alone did not resolve teardown with the large pair. After removing Playwright request interception before streaming and closing contexts explicitly, both 2.4 GB uploads resumed (287 acknowledgements each), matched SHA-256, passed 404/206 checks and decoded at 1190.0284 and 1190.0229 s. Both browsers closed and the harness exited zero. Background proxy conversion finishes separately.
- For tests/recovery.js pass the small speech clip. In a disposable config only, conditionally define MEDIA_RESERVE_BYTES to PHP_INT_MAX when a private local marker exists. Set NX_TEST_MARKER to that same initially absent path for Node. A 507 retained the received part and retry without retransmission matched the original bytes. This is a simulated reserve failure, not actual ENOSPC. Shared playback decoded a frame; access before the grant and after revocation returned 404.
- On loopback with one admin session, eight concurrent readers completed 80 department requests. A single p95 sample went from 1061 ms to 4 ms after removing schema work from routine reads. This does not establish capacity or an SLA.
- Concurrent uploads exposed one prior-link mismatch in the test audit log. Existing rows were preserved. After serializing appends, eight concurrent writes produced eight entries and no additional mismatches.
- Restored the database and uploads under a separate checkout and HTTPS port on the same host, cleared sessions in the restored schema, reset a disposable admin password and verified authenticated playback at 1190.0208 s. Historical demo files removed before the drill were not recoverable. This does not simulate loss of the host.

## Tests and reproduction

Run npm ci --ignore-scripts and npm test in a disposable clone. The test suite includes 80 PHP tests with simulated DB behavior and 53 frontend tests. CI also provisions an isolated MariaDB service and exercises the HTTP API. See tests/acceptance.js for exact assertions. The suite creates records and must not run on live databases.

For the separate large-file test, use a fresh seeded database, APP_URL=http://127.0.0.1:18763, 64-bit PHP, FFmpeg/ffprobe and Chrome. Set DEMO_PASSWORD to the disposable admin password in a separate terminal. Allow at least 10 GiB of free disk. Run the server from the checkout root:

```sh
php -d upload_max_filesize=12M -d post_max_size=14M -S 127.0.0.1:18763 scripts/preview.php
```

From another terminal in the same checkout:

```sh
ffmpeg -f lavfi -i testsrc2=size=640x360:rate=24 -t 1200 -c:v libx264 -preset ultrafast -b:v 16M -minrate 16M -maxrate 16M -bufsize 32M -x264-params nal-hrd=cbr -g 48 -an /tmp/nexsuite-qa.mp4
DISPOSABLE_DB=yes CHROME_CHANNEL=chrome node tests/media-browser.js /tmp/nexsuite-qa.mp4
```

Observed on macOS, PHP 8.5 and MariaDB 12.3: 1,200 seconds, 2,399,786,960 bytes, 287 chunks. After reload at chunk 3, the browser uploader resumed. Input and stored SHA-256 matched. Anonymous request returned 404, authenticated range returned 206, Chrome decoded a frame at 1190.0221 s. Uses the actual API module in a minimal browser page, not the full editor. This is not a WAN throughput benchmark or a test at the 4 GiB ceiling.

## Security review scope

Reviewed application authorization for media, plans, work tasks, narrations, bookmarks, templates, sharing and viewing logs. Added server-side media type checks, transfer locking, size accounting and transactional timeline registration. No independent audit. File signatures alone do not establish safe content. See SECURITY.md.

## Open release gates

- Independent security review, external asset and browser token protection, per-user storage quotas, rich-text review, worker isolation, production load testing and full recovery exercise.
- Full editor and mobile browser workflows; sustained transfers, physical disk exhaustion, proxy limits, codec matrix and actual long-distance connections.
- Full shared viewer UI, additional speech/OCR providers and AI procedures, full translation review and end-to-end coverage of approval, CSV, OJT and learning workflows. A list endpoint check is not a complete workflow test.
- Disabled endpoints documented in README are not supported.
