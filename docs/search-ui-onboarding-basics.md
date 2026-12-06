# Search UI onboarding basics — 2026-10-27

## Current delivery — 2026-11-30

The owner merged dependency repair PR #37 and onboarding PR #38. Combined main
`78602b809f329e545f281d881cb7e6b6954ca44d` passes all 23 CI jobs
([Unit Tests](https://github.com/fullerkris/mifolyo/actions/runs/46335145119),
[Required Checks](https://github.com/fullerkris/mifolyo/actions/runs/46335145085)).
Application/test source matches the 54-pass staging checkpoint `7c1189e`; only
Monitoring's separately verified lockfile changed afterward. The
[operator-release plan](production-release-plan-2026-11-30.md) carries the remaining
production-image, migration/seed, recovery and release-environment acceptance.
The dated checkpoints below retain their recording-time status.

Follow-up to the account-backed hints at `b0ed5a2`
([PR #33](https://github.com/fullerkris/mifolyo/pull/33)), merged into main as
`9a5b762` on November 15. The implementation and staging evidence below were
originally recorded on October 27.

## Integration checkpoint — 2026-11-29

The unavailable Linux dependency repair was recreated and integrated locally.
Merge checkpoint `27a9ad87dd76e9fb56cf7801644d94f0d10f4599` combines recovered
onboarding `a71a08f` with repaired dependency baseline `97979da`, on
`feature/search-ui-onboarding-integrated-2026-11-29`. The original recovery
commits remain available. All 31 runtime-file hashes still match the recovered
source and the deployed staging images.

Fresh verification with the repaired dependencies:

| Check | Result |
|---|---|
| Forum application suite | 158 passed / 956 assertions |
| Query suite, including MongoDB integration | 122 passed / 996 assertions |
| PHP platform/lockfile audits, npm audit and production build | Pass |
| Browser fixtures | 66 passed, two existing mobile skips |
| Full real-service staging suite | 54 passed, zero failures/skips/retries |
| Forum migration → topic seed → Query/assets | Verified; repeated topic seeding preserves community records |
| Style | Forum Pint 130 files; focused Query Pint 11 files pass |
| Deployed source/assets | 31 runtime paths match; shared asset manifest matches the Query image |

The initial staging run passed 47 journeys and exposed an old empty-reply
sentence in the existing desktop/mobile reply-flow assertion. This follow-up
updates that assertion to the recovered onboarding copy. Both affected journeys
then passed, followed by all five previously gated recovery checks, including
real Forum, SMTP and MongoDB outages. The final evidence run invoked the
recovery project's desktop/mobile dependencies and passed all 54 cases together.
The original failure and targeted reruns are retained separately; the coverage
record avoids double-counting.

Staging uses new `mifolyo-search-ui-recreated-20261129_*` database/assets volumes.
Both readiness endpoints return HTTP 200, and all seven services are healthy
after recovery checks. Images:

- Query: `sha256:beadbc0321d7315b38b6a1d5eea927e05485a125f47a1406444bbd1ccae7d12a`
- Forum: `sha256:813341f77443add84f94a99e1a9b24a26825e99682d84c0285d3a27be95b0d67`

Evidence root:
`/Users/kfuller/Documents/MiFolyo-Backups/20261129T190543Z-dependency-recreation-steps-2-10/`.
See `reports/step-10-staging-coverage.json`,
`reports/step-10-deployed-source-binding.json`, and the `step-10-staging-*`
screenshots/traces. Publication and exact-head hosted CI follow the remaining
baseline verification. The owner must review before PR merges; main remains
`9a5b762`. C0 runtime calibration and release/beta acceptance remain open.

## Recovery checkpoint — 2026-11-28

The exact 42-file basics increment was recovered from the original Mac checkout
and committed locally as `52af52d7a90bd5287fa2d7508f4db3eea8158619`, on
`recovery/search-ui-onboarding-basics-2026-11-28`, based on current main `9a5b762`.
That baseline has the same tree as the original `b0ed5a2` base. All 31 retained
runtime-file hashes match the October 27 source-binding record. This subsequent
documentation update changes only current status; the exact recovered snapshot
remains available at `52af52d`.

Fresh verification: 158 Forum tests / 956 assertions, 73 focused Query Engine
tests / 593 assertions, 66 browser-fixture passes with two existing mobile skips,
the frontend production build, focused Pint and whitespace checks passed.
These checks used the existing locked dependencies. The Mac MongoDB extension
is 1.20.0, below the Query Engine requirement of ^1.21; Composer's platform check
fails for that extension. MongoDB integration and real-service staging/outage
tests were not rerun; Docker is stopped. October staging health and image records
below are historical, not a statement of current runtime health.

The recovery branch is local/unpushed. The shared dependency repair `7152506`
awaits transfer from the unavailable Linux workstation, followed by refreshed
audits, hosted CI and integration. C0 runtime remains paused; release/beta
acceptance remains open.

## Reader experience

- `/guidelines` presents eight concise rules, linked from registration, discussion
  lists, full threads, topic browsing and shared navigation. Registration opens it
  in a labelled new tab to retain unfinished fields. Reading links preserve a
  validated local return destination. The draft's unresolved appeals contact and
  unimplemented vote-weight/suspension promises are not presented as live features.
- Registration includes optional native checkboxes for **Reference, Journalism,
  Technology, Science, Creative, Writing, Photography, General**. The owner approved
  these launch topics. Choose 1–3 or leave everything unchecked to skip. Registration
  returns directly to Home or the existing validated search/source/thread/reply
  destination; there is no extra setup screen.
- Account settings can change or clear interests. Preferences belong to the forum
  account, survive login elsewhere, and do not require browser storage or JavaScript.
  CSRF, a rendered-account ID and fresh bearer-token checks protect saves. Failed or
  malformed responses never claim success; reloading settings reads persisted values.
- **Find a conversation** on Home opens `/topics`. The default view uses saved
  interests when present; guests and accounts without interests see all launch topics.
  Topic links override personalization for that view without changing preferences.
- Suggestions are actual public, non-removed, non-NSFW, published source-linked
  threads. Private communities are excluded even for members. Ranking is reply count,
  score, publication time, then ID, all descending, in stable 12-item pages. This is
  forum discovery, with no change to web-search ranking or voting semantics.
- Thread creation includes a **Discussion topic** selector, retained in submitted
  drafts and sent through both JavaScript and ordinary forms. Omitted topics keep
  the existing configured default. Interests do not enroll community memberships.
- Empty web/image results explain the indexed-data boundary and provide a next
  step while retaining the query. Empty discussion lists offer concrete starting
  questions and topic browsing; empty replies respect locked conversations. Topic
  browsing distinguishes no matches, a page beyond available results, and service
  failure, with contextual retry/first-page/source-search links.
- Guidelines, topic lists/pagination, registration and preference forms render on
  the server. The existing source-specific discussion list still uses JavaScript;
  source-linked thread creation and full thread reading work without it.

## Forum API

- `POST /api/auth/register` optionally accepts `interests: ["science", "technology"]`.
- `GET /api/auth/me` returns the current `data.interests` list; legacy accounts with
  no stored preference return `[]`. Login/registration also return account fields.
  Preferences are hidden from generic user/author serialization and explicitly
  included only in the authenticated account payloads.
- Authenticated `PUT /api/auth/interests` requires an `interests` array. `[]` clears
  it. At most three unique, recognized lowercase slugs are accepted. State writes
  lock the account and recheck the active token/expiry. Response:
  `{"data":{"interests":["science"]}}`, private/no-store.
- `GET /api/threads/suggestions?topic=science&page=1` supports an optional launch
  topic and a page in 1–10000. Without a topic it uses the current account's interests
  or all launch topics. Expired supplied tokens receive 401. Response contains the
  existing thread representation plus `meta.topics`, `personalized`, `total`,
  `current_page`, and `last_page`; private/no-store.
- Browser `PUT /account/interests` uses the encrypted server-session token. It
  accepts a `user_id` matching the rendered account and a safe `return_to`.
  `/topics` validates upstream shape and source URLs before rendering.

## Deployment

1. Deploy the forum first and run `php artisan migrate --force`. The additive
   `2026_10_27_010000_add_interests_to_users` migration creates a nullable JSON field;
   it does not backfill interests or change hint enrollment.
2. Run `php artisan db:seed --class=TopicCommunitySeeder --force` in the forum.
   This creates missing launch communities without demo users/content. Repeating
   it preserves existing community names, owners, privacy, counters and discussions.
   Both services' `config/topics.php` files must carry the same launch contract.
3. Deploy the Query Engine and compiled assets. For local staging, use the rebuild
   and recreate commands in [the runbook](search-ui-local-staging.md), then run the
   forum staging seed (which calls the topic seeder and preserves existing content).

No synthetic conversations are created by the production topic seeder. Founder
seeding and release mail/public-origin/beta acceptance remain roadmap work.

## Verification and local review

Verified October 27 against the uncommitted basics working tree:

| Check | Result |
|---|---|
| Initial forum interests/onboarding/registration/thread regressions | 26 passed / 231 assertions |
| Final forum auth/feed/interests/onboarding regressions, including author privacy | 54 passed / 260 assertions |
| Query Engine onboarding/account/search/thread/vote regressions | 68 passed / 513 assertions |
| Browser fixtures | 66 passed; two expected mobile skips for desktop-only scenarios |
| Real-service basics + existing hints | 14 desktop/mobile journeys passed, zero suite retries |
| Real forum outage/recovery | 1 passed; failed saves do not claim success, retry preserves topic/search context |
| Final deployed privacy-corrected forum | 4 focused desktop/mobile registration, persistence, suggestions and no-JavaScript journeys passed; 18 public feed authors checked without exposing interests |
| Presentation | 320/768/1440px in light/dark, keyboard checkbox interaction, screenshots reviewed, no horizontal overflow |
| Build/style/source | Both images/assets built; focused Pint and whitespace checks passed; 22 Query Engine + 9 forum runtime paths match deployed containers, zero mismatches |
| Staging | Seven services healthy; both real-service readiness endpoints HTTP 200; additive migration applied and topic seed completed |

The final PHP and four browser checks cover the last two-file author-privacy
correction. The 14-journey and outage runs preceded it. These overlapping runs
are recorded separately rather than summed into a suite total.

Running images:

- Query Engine: `sha256:ba10d9720ba93f8ed64934df8693088b2946f31daf113ad5e92d383d58b09d88`
- Forum: `sha256:f2dd14a5ea09cb502b6b7674107dda28b10e164ebe592c21a3afe269e7975b46`

Evidence under `services/query-engine/test-results/`:
`onboarding-basics-browser/`, `onboarding-basics-staging/`,
`onboarding-basics-outage/`, `onboarding-basics-final/`, and the refreshed
`onboarding-basics-source-binding.json` (image IDs, source hashes, health and
public-author privacy check).

Review [registration](http://127.0.0.1:18081/register),
[account interests](http://127.0.0.1:18081/account),
[topic suggestions](http://127.0.0.1:18081/topics), and
[guidelines](http://127.0.0.1:18081/guidelines).
Create a new account to review welcome guidance; the existing `staging_reader`
can edit interests but remains unenrolled in hints.

PR #33 hosted CI is verified at exact head
`b0ed5a28d348cc5b64d33e9cc548bbb7673cfe8e`: all
[20 Unit Tests jobs](https://github.com/fullerkris/mifolyo/actions/runs/40549521076)
and [3 Required Checks jobs](https://github.com/fullerkris/mifolyo/actions/runs/40549520889)
passed; both workflows completed successfully on attempt 1. CodeRabbit was skipped.

Publication next: publish the integrated branch and verify its own exact-head
hosted CI after the repaired baseline's remaining checks. PR #33 is already
merged. The hint PR's historical CI, current local integration checks,
real-service staging and release acceptance retain their own scopes.
