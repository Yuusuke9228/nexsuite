# Contributing

Use a disposable clone, PHP with pdo_mysql, mbstring and fileinfo, and Node.js 22+. Tests create and remove fixture files. Never point them at a live installation.

```sh
npm ci --ignore-scripts
npm test
npm audit
git ls-files -z '*.php' | xargs -0 -n1 php -l
```

For screenshots, install Chromium with `npx playwright install chromium`, start the seeded preview from README, and run `node scripts/screenshots.js` with DEMO_PASSWORD set in the environment. Inspect the resulting images for personal data before committing.

Use focused PRs with regression tests. Include English and Japanese text for UI changes, run the catalog checker and explain fallbacks. Add forward SQL changes under sql/migrations with a timestamp prefix; never edit an applied migration. Test a clean install and a repeated migration. Include backup and recovery notes. Do not submit proprietary content, database dumps or real credentials.

For a prerelease, update package metadata and CHANGELOG, verify the staged file list, run CI, smoke test the exported tree and publish a matching v-prefixed tag marked prerelease. Follow SECURITY.md for private reports.
