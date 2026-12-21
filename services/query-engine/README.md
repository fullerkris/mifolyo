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
- `/communities` and `/spheres/{slug}` — discover boards by sphere, find joined
  communities, accept or decline private invitations and see creation progress.
  The [Forum API](../forum-engine/README.md#community-foundations) enforces
  the provisional 30-active-day rule and all membership and moderation roles.
- `/communities/{slug}` — join or leave, browse Latest, Popular and Top posts,
  **Write an original post** or **Start a source discussion**. Owners can edit
  the welcome, rules and links, manage roles and sphere placements, and start a
  public sub-sphere. From web results choose **Discuss → Start a thread** and
  a topic or **Another community** and its short name. Only source discussions
  affect the web result count. Both formats support replies, votes, author
  editing and deletion, reporting and up to eight space- or comma-separated tags.
- `/forum` and `/tags/{tag}` — choose **Forum** on results or enter `#weather`
  on the home page. Search titles, text and replies, combine words with exact
  tags and filter by sphere, community, time and sort order. Follow a tag and
  open **Following** for accessible posts from any community using those tags.
  The [Forum API](../forum-engine/README.md#publishing-and-discovery) applies
  visibility rules to results, counts and popular tags. Following is private.
- `/moderation` — use **Report discussion**, **Report comment** or **Report
  community** to flag an incorrect sphere placement. Owners and moderators
  review open reports with context and current post tags, dismiss, lock or
  remove eligible targets, and see reviewed reports and action history. If an
  author edits the text or tags, reload the queue before deciding. Report
  details and review notes are submitted by POST. Community and moderation
  forms work without JavaScript.
- `/navigators` — signed-in readers can create and switch private research
  workspaces. The Forum service stores one copy of a source per workspace.
  Run its [migrations](../forum-engine/README.md#private-research-navigators) first.
  - **Save to Navigator** on a result lets you pick a workspace, reuse or type a
    collection label, set a review status and add a private note. Select text from
    the indexed excerpt or paste a passage to save a dated highlight.
  - **Add annotation** keeps quotes, personal interpretations and open questions
    together. Mark questions resolved as you work. Filter sources by collection,
    status or search scope; a blank query applies just the selected filters.
  - **Save search** remembers the current filters and scope. Rerun, rename or
    remove searches under **Saved searches**. Private searches and pagination
    use POST. Opening a saved web, exact web or image search explicitly runs
    that public query again from the first page.
  - To search beyond this library, choose **Indexed web**, **Communities** or
    **Research + forum + web** and open **Limit sites or communities**. Enter
    up to eight domains (including their subdomains) or community short names
    per list. Blank means unrestricted within the selected scope. Indexed web
    and combined searches require a query. Domain limits
    run before MongoDB counts, ranking and pagination. Private searches bypass
    public search logging. Combined results link back to matching saved
    sources across pages, with the original reading URLs and notes intact.
  - **View discussions** sends only the source URL. **Save discussion** on a
    thread bookmarks it privately and checks current access on each visit.
    Saving a source, discussion or search alone never turns on alerts.
  - **Switch Navigator** changes the active workspace. During that sign-in,
    **Navigators** returns to its dashboard and save forms preselect it.
    You can change the destination before submitting.
  - **Dashboard** opens the active Navigator's editable template. Choose
    **Customize** to move, order or hide widgets, select pins, spheres,
    followed and muted tags, and set the default feed and suggestion level.
    **Following** matches any of this Navigator's interests. **Latest** and
    **Trending** browse accessible posts. Pin a board to write a post here.
    **Saved & search** opens the original library. Template changes only
    replace the widget arrangement. All controls work without JavaScript.
  - `/communities/{slug}/calendar` — owners create, edit and cancel events
    in UTC. Add one event or the entire schedule to a Navigator; check the
    separate box for alerts. **Calendar** filters upcoming or past events
    by community. Overlapping selections share the latest event.
  - **Watches** lists URL and calendar activity. Watch a URL directly, from
    a saved page or by checking the optional box when saving. Participation
    watches add URLs from linked conversations you start or reply to anywhere
    after enabling the setting in a Navigator. Stopping a watch blocks
    future automatic additions for that URL until you explicitly watch it
    again. Manage watches separately from saved content.
- `/inbox` — opt into direct replies, read activity and mark individual
  updates read or unread. An update shared by several Navigators appears
  once here. See [Forum ownership and delivery rules](../forum-engine/README.md#personalized-dashboards-calendars-and-in-app-activity).

Light/dark preference is stored in `mifolyo-theme`, with the system preference
as the initial default. Web search and pagination use regular GET navigation,
so query text and page state survive refresh and browser history. Source text is
escaped, and result actions require an HTTP(S) URL. Discussion fetches support
sorting, pagination, timeout/retry and stale-response cancellation. The signed-in
UI uses the encrypted forum token in the server-side session for both discussions
and private research.

The design lives in `resources/css/search-ui.css`, shared Blade components and
`resources/js/{search-ui,thread-browser,navigator}.js`; the mark comes from the existing
MiFolyo prototype. Every displayed result and discussion comes from the configured
services. Set `MONGODB_URI` / `MONGODB_DATABASE` to the intended local index and
`FORUM_API_BASE_URL` to the forum service before running the application. The UI
can be developed against an existing index independently of the crawler runtime.

#### Advanced research

Each Navigator has three additional destinations. Selections, filters,
research links and sharing confirmations use request bodies. The Forum
service checks [workspace ownership and library access](../forum-engine/README.md#advanced-research-and-shared-libraries).

- **Citations** — review the title separately from your saved heading. Enter
  authors as `Family, Given; Organization`, check DOI/ISBN suggestions and
  leave unknown fields blank. Filter by collection, select reviewed sources
  and preview APA, MLA or Chicago drafts for web references. Download up to
  500 references as Markdown for Obsidian, text, BibTeX or RIS for Zotero.
  Markdown, BibTeX and RIS retain the original reading URL even with a DOI.
- **Research map** — connect sources, notes, highlights, interpretations,
  questions and visible discussion bookmarks. Explore incoming and outgoing
  connections or use the list. The web index adds separately labelled
  `outlinks` between saved pages. Your own links also work without MongoDB.
- **Sharing** — select up to 100 reviewed citations, choose an audience and
  check the exact fields and URLs before confirming. Only these snapshots
  are shared. Changes to private work do not update a library. Use
  `/libraries` to accept invitations, suggest or review contributions and
  copy a public collection into an independent private Navigator. Community
  libraries also appear under Resources for current members. Copying a
  library leaves watches and alerts off.

#### Community appearance

Owners open **Edit appearance** on the board. Choose a template, place
widgets in three columns, change palette, font, background, navigation,
post layout or monogram, then **Save draft and preview**. Fit, desktop and
mobile previews show the real feed for the saved design. If another tab
changes the draft first, reload the editor to review the new version.
Publish the saved draft or restore a
published version. **Use default view** switches readers to the standard
layout (`?plain=1`). The editor and preview work with JavaScript disabled.

**Advanced HTML and CSS** applies to the custom panel only. For example:

```html
<section class="field"><h2>{{name}}</h2><p>Bring a notebook.</p></section>
```

```css
.field { color: #164565; background-color: #e3f2fb; padding: 16px; }
```

Use paired `section`, `div`, `h2`, `h3`, `p`, `span`, `strong`, `em`,
`small`, `ul`, `ol` and `li` tags with one optional class. Text can use
`{{name}}`, `{{members}}`, `{{description}}` and `{{welcome}}`. The editor
lists the supported CSS properties and ranges. Use a single tag or class
selector and contrasting six-digit hex colors. The server compiles styles
to individual panel elements. Remote content, scripts and global selectors
are outside this vocabulary. Shared controls stay in the application layout.

#### Contributor profiles

Follow a username on a thread or reply to `/contributors/{username}`.
Each page shows up to 12 contributions, newest first. Totals reflect what
you can read now. Reply links go to the exact comment; **Back to contributions**
restores the page. A deleted account or removed reply has no profile link.
The page works without JavaScript. On seeded staging, try
`/contributors/staging_reader` or run `npm run test:staging -- contributors.spec.js`.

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
`npm run test:staging`. Use `npm run test:staging -- navigator.spec.js` for
desktop and mobile journeys covering workspace isolation, saved queries,
highlights, review filters, question resolution and discussion bookmarks.
Use `npm run test:staging -- communities.spec.js` for creation, multiple
placements, moderation and private membership on desktop and mobile. Run the
staging Forum seed after migration so the controlled staging reader is eligible.
Use `npm run test:staging -- publishing.spec.js contributions.spec.js communities.spec.js navigator.spec.js`
for publishing, discovery, author controls, private membership and combined
search, including desktop, 320 px mobile and JavaScript-disabled journeys.
Run `npm run test:staging -- dashboard.spec.js` for dashboard persistence,
watch and reply delivery, and HTML-only event editing and cancellation.
Run `npm run test:staging -- research.spec.js appearance.spec.js` for citation
downloads, maps, audience checks, public copies, member suggestions, owner
previews, publishing, default view and restoration on desktop and mobile.
Reapply the Forum staging seed before these journeys. It supplies a separate
eligible designer so preview requests have their own per-reader quota.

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
