# Security policy

Only the latest alpha is maintained for evaluation. Use GitHub's **Report a vulnerability** under Security for private disclosure. Do not include live credentials, customer files or personal data. Provide the tag, environment, impact and a minimal synthetic example. Do not open a public issue with sensitive details.

## Deployment boundary

- Use only the supplied router, on 127.0.0.1, on an isolated workstation with fake data. Never serve the checkout as an ordinary document root. Static serving bypasses file authorization and can expose configuration, logs, SQL and source files.
- The demo router checks an HttpOnly cookie and record permissions for project files and knowledge attachments. External anonymous playback and other upload paths are not supported. Use a dedicated browser profile; loopback cookies are not port-isolated. Clear site data after testing.
- Do not enable disabled endpoints by removing guards. Treat share URLs, access tokens, local configuration and backups as secrets. Rotate any reused secrets before migration.
- Before production: separately review authentication and token revocation, tenant boundaries, rich text, share expiry, media validation, cache policy and external assets. The development profile adds TLS, authenticated ranges, server-side revocation and login throttling (15 attempts per account, 120 per IP per five minutes, including successes). It still needs quotas, sandboxed media workers, monitoring and full restore drills. Browser bearer tokens remain accessible to same-origin scripts. Do not enable external AI providers with confidential material.
- Tests are not an independent security audit. No production or multi-tenant security guarantee is provided.
