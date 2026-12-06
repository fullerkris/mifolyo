# Query Engine

Current status and runbooks: [primary Obsidian notes](../../DOCUMENTATION.md).
Dated reports below retain their historical scope.

> [!IMPORTANT]
> **Status — current V1 search application; outside F3.** The Query Engine is
> not a Crawl Jobs V2 producer or consumer and is not in the F3 implementation
> path. F6 API/UI provenance work has not started. The procedures below do not
> authorize V2 operation. See the
> [parent remediation plan](https://github.com/fullerkris/mifolyo/blob/2251430290adf2cbcbdde0f031c93da62569cfbc/docs/spider-render-remediation-plan-2026-09-01.md)
> and [F3 implementation plan](https://github.com/fullerkris/mifolyo/blob/2251430290adf2cbcbdde0f031c93da62569cfbc/docs/crawl-jobs-v2-plan.md).

The Query Engine is the main API and web interface for the Moogle search engine. It provides endpoints and web pages for searching web pages and images, retrieving page metadata, exploring page connections (outlinks and backlinks), and viewing search statistics. The Query Engine is built with Laravel and serves as the bridge between users and the indexed data stored in MongoDB.

## Features

- **Keyword Search**: Search for web pages using keywords, ranked by TF-IDF and PageRank.
- **Image Search**: Search for images using keywords and view associated metadata.
- **Suggestions**: Provides search suggestions and fuzzy matching for misspelled queries.
- **Page Connections**: Explore outlinks and backlinks for any indexed page.
- **Statistics**: View search statistics, top searches, and random page recommendations.
- **Web Interface**: User-friendly frontend for searching and browsing results.
- **REST API**: JSON endpoints for integration with other services or clients.

## Setup

### MiFolyo Search UI

The current UI uses Laravel's existing search pipeline and forum proxy:

- `/` — prototype-derived MiFolyo home and keyboard search.
- `/search?q=...&page=...` — server-rendered indexed results; `/search/exact`
  is the spelling-correction opt-out. The JSON `/api/search` interface remains
  available to clients using `Accept: application/json`.
- `/discussions?url=...&title=...` — source-linked discussion browsing. Desktop
  result links enhance to a modal side panel; mobile and non-JavaScript links
  navigate to the full page. Loading discussions requires JavaScript.

Light/dark preference is stored in `mifolyo-theme`, with the system preference
as the initial default. Search forms and pagination use regular GET navigation,
so query text and page state survive refresh and browser history. Source text is
escaped, and result actions require an HTTP(S) URL. Discussion fetches support
sorting, pagination, timeout/retry and stale-response cancellation. The existing
beta thread-creation form accepts a forum token for that submission; it does not
persist the token in browser storage. Account UI and individual comment journeys
are subsequent product work.

The design lives in `resources/css/search-ui.css`, shared Blade components and
`resources/js/{search-ui,thread-browser}.js`; the mark comes from the existing
MiFolyo prototype. Every displayed result and discussion comes from the configured
services. Set `MONGODB_URI` / `MONGODB_DATABASE` to the intended local index and
`FORUM_API_BASE_URL` to the forum service before running the application. The UI
can be developed against an existing index independently of the crawler runtime.

#### Verification

With PHP 8.4+ and the locked MongoDB extension dependency available:

```sh
composer install
npm ci
npm run build
php artisan test
npx playwright install chromium
npm run test:browser
```

`QUERY_MONGO_INTEGRATION_URI` enables the real MongoDB feature tests; they use
randomized, disposable database names. Browser tests start the explicitly gated
`tests/Browser/router.php` fixture server on loopback port 18765 and exercise the
real Blade/JS with deterministic search/forum responses, including simulated
failures. They do not depend on a crawl or a running forum. The fixture entrypoint
is outside `public/` and requires `APP_ENV=testing` and
`SEARCH_UI_BROWSER_FIXTURES=1`; production never loads it. Browser fixtures are
UI behavior evidence, while MongoDB feature tests cover query execution.

If PHP runs in a container, start that same fixture router with the test env
values from `playwright.config.js`, expose it on a loopback port, and run
`SEARCH_UI_BASE_URL=http://127.0.0.1:18765 npm run test:browser`. This override must
point to the fixture server: each test checks its response marker. Screenshots
and failure traces are written to ignored `test-results/`.

For validation with the actual search and forum services, use the dedicated
[local staging stack](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FDocumentation%2FSearch%20UI%20Local%20Staging) and
`npm run test:staging`.

### Using Docker

The recommended way to run the Query Engine is with Docker. This ensures all dependencies are handled and the service runs in an isolated environment.

1. **Install Docker**:  
   Follow the instructions for your OS on the [Docker website](https://docs.docker.com/get-docker/).

2. **Review Local Configuration**:
   The service-local `docker-compose.yml` hardcodes its local development
   Laravel, PostgreSQL, MongoDB, and Redis values. It does not load
   `services/query-engine/.env`, so creating or editing that file does not
   configure this Compose stack. Use the root Compose definition for the
   integrated repository environment; any configurable service-level setup
   needs an explicit reviewed Compose override rather than undocumented `.env`
   assumptions. Never use the local hardcoded values in production.

3. **Build and Run**:  
   In the `services/query-engine` directory, run:
   ```bash
   docker compose build
   docker compose up
   ```

### Without Docker
PHP 8.4.1 or newer is required, matching `composer.json`, the PHP 8.4 Docker
runtime, and the PHP 8.4 CI job. The process of running the Query Engine without
Docker is a bit more involved, as it requires setting up the environment
manually. For now, refer to the official Laravel documentation for setting up a
Laravel application locally: [Laravel Installation](https://laravel.com/docs/installation).

## Historical V1 legacy search-term retirement (do not execute)

Raw search-term telemetry is retired. The historical one-time cleanup was an
explicit, idempotent operator action:

```bash
php artisan security:purge-legacy-search-terms
```

The command is retained only to interpret the
[legacy release checklist](https://github.com/fullerkris/mifolyo/blob/2251430290adf2cbcbdde0f031c93da62569cfbc/docs/immutable-pipeline-release-cutover.md),
which is not executable current guidance. Any future cleanup needs a new,
reviewed operator plan; startup, migrations, scheduling, and deployment never
run it automatically. That checklist does not define Crawl Jobs V2 release
membership or its rollback boundary. A future V2 release must use one exact
reviewed compatibility manifest plus every image field and contract, Lua
source-set, guard-core, and commit-guard artifact required by the canonical
contract and F3 plan. Those authorities own exact membership; do not infer it
from this README. The first successful `CJ2_START_REQUEST`, recorded before DNS,
is the future V2 ordinary rollback boundary.

The command deletes only logical `top_searches` through Laravel's configured
prefixed Redis connection, preserves `total_searches`, and reports no stored
content. Never use Redis `FLUSHDB` or `FLUSHALL` for this cleanup.

## Frontend Dependency Security

The query image uses `npm ci` so `package-lock.json` is the deterministic input
to every frontend build. Do not replace it with `npm install` in the Dockerfile
or regenerate the lockfile without rerunning the audit and production build.
The Docker context excludes `.env` and every `.env.*` file, including
`.env.example`; environment-specific credentials and endpoints must enter at
runtime, never through an image layer.

### Remediation baseline

The 2026-08-09 remediation reduced the runtime-image npm audit from 10
vulnerable packages (2 critical, 7 high, and 1 moderate) to zero. Direct
dependency floors remain within their existing major versions, while the
lockfile resolves the following patched graph:

| Package | Resolved version | Security result |
|---|---:|---|
| `axios` | `1.19.0` | Replaces versions affected by SSRF, proxy/header leakage, prototype-pollution gadgets, and denial of service advisories |
| `follow-redirects` | `1.16.0` | Fixes cross-domain authentication-header leakage |
| `form-data` | `4.0.6` | Fixes weak multipart-boundary generation and CRLF injection |
| `concurrently` | `9.2.4` | Removes the vulnerable Lodash dependency and selects patched `shell-quote` |
| `shell-quote` | `1.9.0` | Fixes command injection and quadratic-complexity denial of service |
| `vite` | `6.4.3` | Fixes development-server file-read and filesystem-deny bypass advisories |
| `postcss` | `8.5.26` | Fixes source-map path traversal, arbitrary file reads, and CSS output XSS |
| `rollup` | `4.62.4` | Fixes arbitrary file writes through path traversal |
| `nanoid` | `3.3.18` | Fixes non-terminating custom generator cases |
| `picomatch` | `2.3.2` and `4.0.5` | Fixes regular-expression denial of service and unsafe glob matching |

This is a point-in-time baseline, not a permanent guarantee. The npm advisory
database changes independently of the repository, so rerun the gate for every
dependency update and immediately before image promotion.

### October 22, 2026 audit follow-up

PR #32's image audit identified two high-severity vulnerable packages in the
locked graph: `follow-redirects` 1.16.0 and Vite 6.4.3. The patch updates only
those resolved packages to **1.16.1** and **6.4.5**, respectively, and raises
the Vite dependency floor to `^6.4.5`.

The redirect update addresses
[array-form credential stripping](https://github.com/advisories/GHSA-q3jh-wrc6-jgq8)
and [sensitive-header regex escaping](https://github.com/advisories/GHSA-8r9p-f939-6h3c).
The Vite patch incorporates the bundled editor-launch fixes plus
[cross-origin middleware execution](https://github.com/advisories/GHSA-9jrq-w75r-8gcw)
and [filesystem allow-list handling](https://github.com/advisories/GHSA-rq7h-c2jc-7f22).
Validate the source graph, production assets and rebuilt image through the
same gate below; the earlier table records the historical baseline.

Local verification on 2026-10-22: clean `npm ci`, zero vulnerabilities in both
the source and rebuilt-image audits, successful production assets, and **66
browser passes / two existing skips** against the rebuilt image. Its identity
is `sha256:fd23bed25ec3de6cdba0c3400dd1c3f1eb3d19bc560405d1e8046032376b301a`;
asset ownership and embedded-environment-file checks also pass.

### Verification gate

With Node.js available, validate the source dependency graph and production
assets from this directory:

```bash
npm ci
npm audit --audit-level=low
npm run build
```

From the repository root, rebuild and audit the exact isolated-test image:

```bash
docker compose --project-name mifolyo-v1-baseline-test \
  --file scripts/docker/v1-baseline.compose.yml \
  build query-engine
docker run --rm --entrypoint npm \
  mifolyo-v1-baseline-test-query-engine:local \
  audit --audit-level=low
```

Both audits must report `found 0 vulnerabilities`, the Vite production build
must complete, and the rebuilt application must pass `/api/health/ready` before
promotion. Do not use `npm audit fix --force`; review major-version changes
separately and validate their application behavior.

### Non-root asset handling

The image builds frontend assets before switching to `query-engine-user`, then
recursively assigns `public/` to `query-engine-user:www-data` and pre-creates
`/assets` with the same ownership. In the isolated stack, `query-assets` runs as
`1000:33` with no network and copies that output into the shared `query-public`
volume. Caddy mounts the volume read-only. This ownership transition is
required for repeatable startup from a fresh volume; do not solve asset
permission failures by running the copier as root.
