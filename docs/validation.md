# Release validation: development branch

**Not a production release.** The development branch also has a [loopback HTTPS staging profile](../deploy/README.md). Do not apply these results to the alpha tag.

## HTTPS staging results

Caddy to PHP-FPM, private MariaDB, synthetic data. Run the tests below separately on an isolated seeded installation with DISPOSABLE_DB=yes, NX_TLS=yes, NODE_EXTRA_CA_CERTS pointing to the test CA and DEMO_PASSWORD injected privately.

- node tests/acceptance.js: 89 HTTP checks, including department CSV import, approval, blocking pending shares, learning assignment, two-item skill progress bulk save, OJT task progress readback and logout revocation.
- node tests/screens.js chromium and node tests/screens.js webkit: navigation, dashboard separation, opening the manual editor and typing Japanese and ASCII into a new knowledge draft. WebKit used a narrow viewport, not physical hardware. CI also runs the screen test on Firefox over loopback HTTP.
- CHROME_CHANNEL=chrome node tests/media-browser.js /path/to/test.mp4: 2,399,786,960 bytes, 1,200 seconds, interrupted after three chunks, resumed with 287 total acknowledged requests, SHA-256 matched, anonymous 404, authenticated 206 and Chrome decoded at 1190.0201 seconds.
- node tests/integrations.js /path/to/speech.mp4: local faster-whisper recognized “Inspect the package. Check the label. Record the result.” Tesseract indexed a synthetic PNG found by a word absent from its parent article. Requires server-configured local tools, English language data and Chrome. Also checked four nonpublic file paths.
- Restored a disposable dump into a second schema (61 tables in each), checked subtitle and OCR records, and compared extracted uploads recursively. Not a full disaster recovery exercise.

## Tests and reproduction

Run npm ci --ignore-scripts and npm test in a disposable clone. The test suite includes 80 PHP tests with simulated DB behavior and 53 frontend tests. CI also provisions an isolated MariaDB service and exercises the HTTP API. See tests/acceptance.js for exact assertions. The suite creates records and must not run on live databases.

For the separate large-file test, use a fresh seeded database, APP_URL=http://127.0.0.1:18763, 64-bit PHP, FFmpeg/ffprobe and Chrome. Set DEMO_PASSWORD to the disposable admin password in a separate terminal. Allow at least 10 GiB of free disk. Run the server from the checkout root:

```sh
php -d upload_max_filesize=12M -d post_max_size=14M -S 127.0.0.1:18763 scripts/preview.php
```

From another terminal in the same checkout:

```sh
ffmpeg -f lavfi -i testsrc2=size=640x360:rate=24 -t 1200 -c:v libx264 -preset ultrafast -b:v 16M -minrate 16M -maxrate 16M -bufsize 32M -x264-params nal-hrd=cbr -g 48 -an /tmp/nexsuite-qa.mp4
CHROME_CHANNEL=chrome node tests/media-browser.js /tmp/nexsuite-qa.mp4
```

Observed on macOS, PHP 8.5 and MariaDB 12.3: 1,200 seconds, 2,399,786,960 bytes, 287 chunks. After reload at chunk 3, the browser uploader resumed. Input and stored SHA-256 matched. Anonymous request returned 404, authenticated range returned 206, Chrome decoded a frame at 1190.0221 s. Uses the actual API module in a minimal browser page, not the full editor. This is not a WAN throughput benchmark or a test at the 4 GiB ceiling.

## Security review scope

Reviewed application authorization for media, plans, work tasks, narrations, bookmarks, templates, sharing and viewing logs. Added server-side media type checks, transfer locking, size accounting and transactional timeline registration. No independent audit. File signatures alone do not establish safe content. See SECURITY.md.

## Open release gates

- Independent security review, external asset and browser token protection, per-user storage quotas, rich-text review, worker isolation, production load testing and full recovery exercise.
- Full editor and mobile browser workflows; simultaneous transfers, failure recovery under disk exhaustion, proxy limits, codec matrix and actual long-distance connections.
- Anonymous playback of shared media, additional speech/OCR providers and AI procedures, full translation review and end-to-end coverage of approval, CSV, OJT and learning workflows. A list endpoint check is not a complete workflow test.
- Disabled endpoints documented in README are not supported.
