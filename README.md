# Candler

Candler is a self-hosted inventory and advisory tracker for WordPress components and dependencies in Composer and npm lockfiles. It matches recorded versions against advisory sources and lets a team review and track findings.

## Run locally

You need PHP 8.4.1 or newer with SQLite, Composer 2, and Node.js 22.12 or newer in the Node 22 series (or Node 24 LTS) with npm. Composer checks the remaining PHP extensions.

From a fresh clone or extracted source archive:

```sh
composer install --no-interaction
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm ci --ignore-scripts
npm run build
```

Run these setup commands in a new directory. Replacing a working installation's application key can break existing sessions and encrypted data.

### Try the sample

```sh
php artisan candler:demo
php artisan serve --host=127.0.0.1 --port=8000
```

Choose a password when prompted. Open <http://127.0.0.1:8000/login>, sign in as `demo@example.test`, and follow the prompt to set up two-factor authentication. Open **Assets** to see a fictional WordPress site and **Findings** to see its sample advisory. This sample needs no API keys or mail account and uses no third-party feed data. Keep the demo on your own machine.

### Run the tests

```sh
composer test
```

Tests use an in-memory SQLite database and mock provider integrations. A few optional checks skip when their real feed files, Linux runtime, or other prerequisites are absent. They never require the original hosted Candler service.

## Operate your own installation

Start with a fresh database separate from the demo. Use HTTPS, `APP_ENV=production`, `APP_DEBUG=false`, and your own application key and mail settings. Serve only the `public/` directory. Create the first account through registration, verify its email, and enroll in two-factor authentication.

Run `php artisan schedule:run` once a minute from your host scheduler so Laravel can dispatch work at the intervals defined by Candler. Run persistent queue workers for the `feeds`, `inventory`, and `default` queues. Separate the feed worker so a long import doesn't delay inventory or account emails. Keep the retry interval longer than the worker timeout.

- For WordPress advisories, obtain your own Wordfence Intelligence key and set `WORDFENCE_API_KEY`. Read the [Wordfence terms](https://www.wordfence.com/wordfence-intelligence-terms-and-conditions/). `php artisan candler:sync-feeds` queues eligible Wordfence and CISA catalog work. `php artisan candler:feed-status` reports results. The scheduler checks hourly and normally limits full downloads to once per day.
- For dependency imports, create your own GitHub App following [the setup guide](docs/github-app.md). GitHub integrations are optional.
- OSV is used for supported npm and Composer versions. CISA KEV adds known exploitation information. Preserve source notices when displaying advisory data. A result with no known match cannot establish that software is safe.

Back up your database, application key and environment settings securely. Keep keys, customer data, uploaded records and downloaded feeds out of Git.

## License

Candler's code is released under the [MIT License](LICENSE). Third-party fonts, packages and advisory data keep their own terms. See [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
