# NexSuite

[Visual walkthrough: from a packing video to supervised practice](docs/visual-tour.md)

Development branch: [HTTPS staging](deploy/README.md) · [Test evidence and outstanding risks](docs/validation.md)

[日本語](README.ja.md) · [Security](SECURITY.md) · [Contributing](CONTRIBUTING.md) · [Release notes](CHANGELOG.md)

Self-hosted video work instructions, searchable knowledge and team training records.
Turn a repeated demonstration into a manual, add a quiz, then review progress by department.

**Development branch · Local evaluation only.** Use synthetic data on a trusted workstation.
Do not expose this build to a network or store private files. [Read the deployment blockers](SECURITY.md).

![English manual library with three example drafts](docs/manuals.png)

## Try a training workflow

1. Open **Manuals** and choose *Visual inspection guide* from the optional demo.
2. Add a short test clip, instructions and a knowledge check. Save as a draft.
3. Choose a department or specific audience before publishing. Use a separate viewer account to check what learners see.
4. Review completions and quiz results in **Analytics**. Track practical work separately in **Training** with skill maps and OJT plans.

![English operations dashboard for the demo installation](docs/analytics.png)

## Quick start (Bash)

Use PHP 8.3+ CLI with PDO MySQL, mbstring, fileinfo and OpenSSL, MariaDB (tested locally on 12.3), Git and a modern browser. The UI loads third-party assets from CDNs; allow internet access for the demo. FFmpeg and ffprobe on PATH are recommended for media processing. Node.js 22+ is for development only.

Create a dedicated **empty** utf8mb4 database called `nexsuite` and a password-protected account with schema and data privileges on that database only. Do not use root. Run as an unprivileged OS user with write access to this checkout.

```bash
git clone https://github.com/Yuusuke9228/nexsuite.git
cd nexsuite
git rev-parse HEAD  # include this revision in bug reports
export DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME=nexsuite DB_USER=nexsuite
export APP_URL=http://127.0.0.1:18761
read -rsp 'Database password: ' DB_PASS; echo
read -rsp 'New admin password (14–72 bytes): ' ADMIN_PASSWORD; echo
export DB_PASS ADMIN_PASSWORD
php scripts/manage.php install
unset DB_PASS ADMIN_PASSWORD
# Optional: three departments and three drafts, no videos or extra accounts
php scripts/manage.php demo
php -S 127.0.0.1:18761 scripts/preview.php
```

Open [the English UI](http://127.0.0.1:18761/index.html?lang=en) and sign in as **admin** with the password you chose. Stop the preview with Ctrl+C. There is no default password. For Unix sockets set DB_SOCKET before installation. ADMIN_EMAIL defaults to admin@example.org.

Installation builds [the schema](sql/schema.sql), applies [migrations](sql/migrations) and creates local configuration and a lock. Never commit those files. Demo data requires empty departments and projects. If installation fails partway, inspect the CLI error and retry in a fresh checkout and empty database, not by rerunning SQL over existing data.

## Development branch

The quick start uses `main`. Only to reproduce the older alpha, run `git switch --detach v0.1.0-alpha.1` immediately after cloning and entering the directory. That tag predates the large-media migration. On the development branch use 64-bit PHP with fileinfo. Stop active uploads before upgrading: old partial transfers must restart. Run the migration before accepting uploads. Reserve room for the parts, the assembled file, temporary files and editing proxies. See [validation and limitations](docs/validation.md).

## Upgrades and recovery

Stop writes. Back up the entire database, uploads, api/config.local.php and installed.lock outside the checkout. Verify restoration in isolation. Review release notes, switch to the target tag and run `php scripts/manage.php migrate` once. Check sign-in, access boundaries and media playback before resuming. MariaDB DDL can commit implicitly. Roll back by restoring the matching code, database and files together. No upgrade from private forks has been certified.

## Scope

English and Japanese interfaces are available. Catalogs also include Chinese (Simplified), Indonesian, Spanish, Thai and Vietnamese. Some screens and messages still have untranslated strings. Provide translated content and subtitle tracks separately. Catalog checks do not assess translation quality.

Public registration, browser installation, sample-account provisioning, SSO/SCIM and HTML downloads are disabled in this build. Some legacy help pages describe disabled features. Optional speech, OCR and local AI tools are outside the tested quick start.

## Commercial use

The [ISC license](LICENSE) permits commercial use with its notice retained. Potential services include onboarding, content migration, integration and training. This preview includes no hosted service, SLA or production warranty. Review [third-party notices](THIRD_PARTY.md) before redistribution.
