# MiFolyo Forum Engine

Current status and runbooks: [primary Obsidian notes](../../DOCUMENTATION.md).
Dated reports below retain their historical scope.

Laravel service for MiFolyo's community platform (communities, posts, comments, moderation).

## Requirements

- Docker and Docker Compose plugin

## Quick Start (Repo Root)

1. From the repository root, start infra + service:

   ```bash
   ./scripts/fullstack.sh up
   ```

   This command auto-creates `services/forum-engine/.env` and generates `APP_KEY` if needed.

2. Open the app at `http://localhost:8000`.

3. View logs:

   ```bash
   ./scripts/fullstack.sh logs
   ```

## Service-Only Start (from this directory)

1. From `services/forum-engine`, create an env file:

   ```bash
   cp .env.example .env
   ```

2. Generate an application key:

   ```bash
   php artisan key:generate
   ```

   If PHP is not installed locally, run:

   ```bash
   docker compose run --rm forum-engine php artisan key:generate
   ```

3. From repo root, start shared infra only:

   ```bash
   docker compose -f scripts/docker/infra.compose.yml -p mifolyo-stack up -d postgres redis
   ```

4. In this directory, start only forum service:

   ```bash
   docker compose up --build forum-engine
   ```

## Services in `docker-compose.yml`

- `forum-engine` (Laravel app only)

## Notes

- Current scaffold defaults to PostgreSQL and Redis.
- Shared infra is defined in `scripts/docker/infra.compose.yml`.
- Forum Engine searches conversations and tags in PostgreSQL. Query Engine
  searches the web index and combines the results in private Navigators.

## Health Endpoints

- `GET /api/health/live`
- `GET /api/health/ready`

Responses include `X-Request-Id` for request tracing.

## Rate Limits

- `throttle:auth` for register/login
- `throttle:account-recovery` for password recovery/deletion (10/minute per IP)
- `throttle:api-read` for read endpoints
- `throttle:api-write` for write endpoints
- `throttle:mod-actions` for moderation actions

## Search Gateway Config

Configured in `config/services.php` under `search` and backed by env vars:

- `SEARCH_API_BASE_URL`
- `SEARCH_API_TIMEOUT_SECONDS`
- `SEARCH_API_CONNECT_TIMEOUT_SECONDS`
- `SEARCH_API_RETRY_ATTEMPTS`
- `SEARCH_API_RETRY_DELAY_MS`

## Current API Endpoints

- `GET /api/feeds/home` (supports `sort=hot|new|top`, `per_page`)
- `GET /api/feeds/community/{community:slug}` (supports `sort=hot|new|top`, `per_page`)
- `POST /api/auth/register`
- `POST /api/auth/login`
- `GET /api/auth/me` (Bearer token)
- `POST /api/auth/logout` (Bearer token)
- `POST /api/auth/onboarding` (Bearer token; complete `welcome` or `discuss`)
- `PUT /api/auth/interests` (Bearer token; replace or clear optional interests)
- `GET /api/threads/suggestions` (optional `topic`, `page`; saved interests by default)
- `GET /api/threads/search` (public and accessible private posts, replies and tags)
- `PUT` or `DELETE /api/tag-follows` (Bearer token)
- `POST /api/threads` (Bearer token), `GET /api/threads/by-url`, `POST /api/threads/counts`
- `POST /api/auth/forgot-password`
- `POST /api/auth/reset-password`
- `DELETE /api/auth/account` (Bearer token, current password, confirmation)
- `GET /api/communities`
- `POST /api/communities` (Bearer token)
- `POST /api/communities/{community:slug}/join` (Bearer token)
- `POST /api/posts` (Bearer token)
- `GET /api/posts/{post}`
- `GET /api/posts/{post}/comments`
- `POST /api/posts/{post}/comments` (Bearer token)
- `PATCH` or `DELETE /api/posts/{post}` and `/api/posts/{post}/comments/{comment}` (author only)
- `POST /api/votes` (Bearer token)
- `POST /api/reports` (Bearer token)
- `GET /api/mod/queue` (Bearer token, moderator/owner)
- `GET /api/mod/actions` (Bearer token, moderator/owner)
- `POST /api/mod/actions` (Bearer token, moderator/owner)
- `POST /api/mod/reports/{report}/dismiss` (Bearer token, moderator/owner)

## Community foundations

Run `php artisan migrate` first. The migration adds the launch spheres, maps
existing topic boards to them, and credits distinct historical post, comment
and vote dates. Re-running the topic seeder does not reinstate removed placements.

- `GET /api/communities` accepts `sphere` (slug), `mine=1`, `page` and `per_page`.
  The paginated `data` includes placements and the reader's role. `spheres`
  lists full spheres. `eligibility`, `invitations` and `moderator` are specific
  to the current viewer. An invitation conveys a name and slug, not read access.
- `GET /api/communities/{slug}` returns the profile, moderators, related boards,
  sub-spheres and recent visible sub-sphere discussions. Use the existing
  `/api/feeds/community/{slug}` with `sort=new|hot|top` for posts. On
  `/api/feeds/home`, `spheres[]=technology&spheres[]=education` matches either
  placement without repeating a post. Private boards require membership.
- `POST /api/communities` accepts `name`, optional `description`, `is_private`
  and `spheres` (1–8 full sphere slugs, default `general`). The creator becomes
  the owner. The provisional gate is 30 distinct UTC activity days, not account
  age or level. Signed-in community, feed, thread, vote and Navigator use counts;
  token checks and background counts do not. Only a capped total and last date
  are stored for this gate. The directory records today's visit before returning
  progress. Creation returns 403 before eligibility.
- Under `/api/communities/{slug}`, `POST /join` joins a public board or accepts
  a private invitation. `DELETE /invitation` declines a pending invitation.
  `DELETE /membership` leaves a board; owners cannot leave.
  Owners use `POST /members` with `username` and `operation` (`member` or
  `moderator`; also `invite` or `remove` on private boards). `PUT` on the
  profile updates `description`, `welcome`, `rules` and up to five `resources`
  with `label` and an HTTP(S) `url`.
- Owners can `POST /placements` with `sphere` or `DELETE /placements/{id}`.
  Eligible public board owners can `POST /sub-spheres` with `name` and optional
  `description`. The new public board has independent members and discussions.
  After manual review, `php artisan spheres:promote <slug>` makes the same sphere
  available for other boards. IDs, slugs, placements and parent links survive.
  Promotion criteria and final governance are still open.

### Reporting and decisions

`POST /api/reports` takes `reportable_type` (`post`, `comment` or `placement`),
`reportable_id`, `reason` and `details` (required for a disputed placement).
Send `thread_id` for thread context or `community_slug` to bind the placement
to the board being viewed. Duplicate open reports by the same person
return 409. Queue status is `open`, `resolved` or `dismissed`. Only owners and
moderators of the affected community can review its reports and action history.
Use `POST /api/mod/actions` with `report_id`, `target_type`, `target_id`,
`action` (`remove` or `lock`) and `reason`. A placement requires a matching
open report and supports removal only. A re-added placement gets a new ID.
Dismiss with a `reason` at `/api/mod/reports/{report}/dismiss`. Decisions lock
and recheck the report; a closed report cannot be acted upon again.

Run `vendor/bin/phpunit --filter 'CommunityEndpointsTest|ReportsModerationEndpointsTest'`.
`scripts/smoke-forum.sh` checks the gate before provisioning its disposable
local Compose fixture. For a separate test stack use `--no-stack` with
`MIFOLYO_BASE_URL` and an eligible test account's `MIFOLYO_SMOKE_CREATOR_TOKEN`.

## Publishing and discovery

Run `php artisan migrate` before upgrading Query Engine. The author-revision
migration must run before `2026_12_13_040000_add_publishing_and_discovery`.

- Send `community_slug`, `title` and `body` to `POST /api/posts` for an original
  text post. Use `POST /api/threads` with `source_url` and optional `body` to
  discuss a page. The existing `/api/posts` link form (`content_type: link`
  with `url`) also works. Only links receive a V1 identity and appear in URL
  lookups and counts. `reading_url` retains the submitted URL including the
  fragment; fall back to `source_url` for older rows.
- Both formats support `tags`: up to eight strings of 1–40 letters, numbers,
  combining marks, underscores or hyphens, beginning with a letter or number.
  A leading `#` is optional. Tags are lowercased and deduplicated.
- Send the current `content_revision` on every author PATCH or DELETE. PATCH
  replaces supplied fields (`title`, `body`, `tags` for posts; `body` for
  replies). Omitted tags are preserved; `[]` clears them. A real change marks
  the item edited and advances its revision. Source and community are fixed.
  Stale edits return 409, locked content 423. The moderation queue includes
  current post tags. Send the reviewed `content_revision` when locking,
  removing or dismissing to reject intervening edits. Author deletion
  removes attribution, text and tags while preserving replies and vote records.
- `GET /api/threads/search?q=rain%20%23weather` matches text in posts or
  visible replies and requires every `#tag` (up to 20 words and eight tags).
  A single bare term also matches an exact tag. Optional filters: `tag`,
  `community` and `sphere` slugs, `period=day|week|month|year`,
  `sort=relevance|new|hot|top`, `following=1` (authenticated) and `page`.
  PostgreSQL uses weighted title/body full-text search, a reply search and
  partial GIN indexes. SQLite uses a literal development fallback.
- Results contain up to 12 unique posts, a `matching_comment_id` when
  applicable and `popular_tags` for the complete filtered set. Membership,
  publication time, moderation, deletion and NSFW rules apply before totals
  and pagination. Send `{"tag":"weather"}` to PUT/DELETE `/api/tag-follows`.
  Follows are private, idempotent and limited to 100 per account. They select
  a feed, with no alerts or changes to community membership.

Run `vendor/bin/phpunit --filter 'PublishingDiscoveryTest|ContributionTest'`.

## Private Research Navigators

Run `php artisan migrate` before using these endpoints. All require a current
bearer token. Access is scoped to the owner, then to the selected Navigator.
Account deletion cascades to the owner's Navigators, sources, annotations,
saved searches and discussion bookmarks. Saving does not publish or subscribe.

- `GET /api/navigators` lists names, source counts and the collection labels
  currently in use in each Navigator. `POST /api/navigators`
  creates a workspace with `name` (up to 80 characters). `PUT` and `DELETE`
  `/api/navigators/{id}` rename it or delete it when empty. All three save
  endpoints accept either `navigator_id` or a new Navigator `name`.
- `POST /api/navigator-sources` accepts `source_url`, `title`, optional `collection`,
  `note`, `review_status`, and an optional first `passage` with `accessed_on`.
  The first save returns 201. A repeat of the same V1 URL in that workspace
  returns 200 with `created: false` and preserves the existing fields. The
  original reading link is retained, including its fragment.
- `POST /api/navigators/{id}/search` takes `q` (up to 200 characters), `scope`
  (`all`, `sources`, `notes`, `highlights` or `questions`), `collection`,
  `review_status` and `page` in the body. It returns up to 12 sources ordered by
  last update, plus the Navigator's saved searches and discussion bookmarks.
  `sources` matches titles, URLs and collections; `notes` matches notes,
  interpretations and questions. `highlights` and `questions` return only the
  matching annotations, with resolved questions excluded from `questions`.
- Additional private scopes: `indexed`, `communities` and `combined`. Web and
  combined searches require `q`. Optional `domains` (web) and `communities`
  (forum) accept up to eight hostnames or community slugs respectively. A
  combined search accepts both, plus library filters. Query Engine reads the
  web index directly and may send up to 12 `web_urls` for V1 matching. The
  response includes `forum` results where applicable, and references to the
  filtered library (`id`, `page`) for matching links and web results. Saving
  stores the scope and filters; reruns check current membership.
- `PUT` and `DELETE` `/api/navigators/{id}/sources/{source}` require the
  current `revision`. PUT accepts a title, collection, note and `review_status`
  (`unread` by default, `reviewing`, `relevant`, `needs_verification`,
  `conflicting`, `referenced` or `archived`). A stale revision or an attempt
  to delete a nonempty workspace returns 409.
- `POST /api/navigators/{id}/sources/{source}/annotations` accepts `accessed_on`
  (YYYY-MM-DD), at least one of `passage`, `commentary` and `question`, and
  optional `resolved`. Use `PUT` or `DELETE` on the same path with `/{annotation}`
  appended. Each write requires and advances the parent source's `revision`.
  Removing a source removes its annotations in this Navigator only.
- `POST /api/navigator-searches` saves a unique `label` with a private scope,
  query and filters, or `web`, `exact` or `images` with a required query
  (up to 500 characters) and no private filters. Use `PUT` with `label` to rename
  or `DELETE` to remove `/api/navigators/{id}/searches/{search}`.
- `POST /api/navigator-discussions` bookmarks a readable, published `post_id`
  once per Navigator. Access is checked again when listing bookmarks. Unavailable
  discussions return a null title and post ID; the owner can still use
  `DELETE /api/navigators/{id}/discussions/{bookmark}`.

## Personalized dashboards, calendars and in-app activity

Run `php artisan migrate` before upgrading either service. The additive
`2026_12_14_000000` migration gives existing workspaces a Research layout on
read. Watches, reply alerts and calendar alerts start off. No scheduler, mail
service or queue worker is needed.

- `POST /api/navigators` also accepts `template` (personal, research, community,
  newsroom, learning, project or blank) and optional `copy_interests`. This
  takes a one-time snapshot of matching account spheres, except for Blank.
  `POST /api/navigators/{id}/dashboard` reads widgets or the editor (`edit:
  true`). Following matches pinned communities, spheres **or** workspace tags;
  latest and trending cover visible posts. Muted tags apply to all three.
  Feed selection and paging in the body override the default for one request.
- `PUT /api/navigators/{id}/dashboard` requires the last `revision` (409 on
  conflict). Send a `template` to replace just the arrangement, or `layout`
  (left, center and right arrays of unique widget IDs), `feed`, `pins`,
  `spheres`, `tags`, `muted` (up to 24 per list) and `recommendations`
  (`regular`, `fewer` or `off`). Membership, roles and global tag follows are
  independent of these private settings.
- `GET /api/communities/{slug}/events` returns the upcoming agenda, `past=1`
  returns history and `event={id}` opens a single event. Only owners publish
  with POST (`title`, `location`, optional `details`, `starts_at`, `ends_at`
  as `YYYY-MM-DDTHH:mm` UTC). PUT or DELETE on `/{event}` requires the current
  revision. Cancellation keeps the event and its links.
- `POST /api/navigators/{id}/calendar/entries` selects `community_id` **or**
  `community_event_id`, optionally `alerts: true`. PUT `alerts` or DELETE
  `/{entry}` to manage. `POST /api/navigators/{id}/calendar` reads a live
  agenda (`community_id`, `past`, `page`), with one row per event even when
  selections overlap. Inaccessible selections expose only removal handles.
- `POST /api/navigators/{id}/watches` lists watched URLs and activity. PUT
  `source_url` to watch new discussions by V1 identity, or PUT `participation`
  to enable/disable adding URLs when posting or replying anywhere. A source
  save may explicitly include `watch: true`. Deleting a saved note never
  changes a watch. DELETE `/{watch}` to stop; a hash-only exclusion prevents
  automatic re-addition even after participation is toggled. Remove active
  watches and calendar selections before deleting a Navigator.
- `GET /api/inbox` returns account activity and unread count; PUT `replies`
  controls direct replies to a post or immediate parent comment. PUT `read`
  on `/api/inbox/{item}` changes one shared read state. Publishing records
  references transactionally in batches of 250 selections. Unique recipient
  and occurrence keys (post, comment, or event revision) prevent duplicates.
  Self-events are skipped. Current membership, publication, moderation,
  author deletion, sensitive-content restrictions and active selection links
  are checked before counting or paging. Stopping a watch removes its activity
  unless another selection still matches. Account deletion cascades private data.

## Advanced research and shared libraries

`2026_12_14_010000` adds reviewed citation metadata, private research links,
libraries, invitations and reference snapshots. All private reads and writes
use the authenticated account. Responses are private and non-cacheable.

- `POST /api/navigators/{id}/citations` selects by `collection` or a list of
  `sources` (up to 500 IDs). A saved heading and identifiers inferred from
  the heading or URL are suggestions until reviewed. `PUT` or `DELETE`
  `/api/navigators/{id}/sources/{source}/citation` saves or resets the review
  using the same `revision` as the source and annotations. The required
  citation `title` is independent of the private saved title. Optional fields:
  `authors` (semicolon-separated), `publisher`, `published` (year or ISO date),
  `accessed` (ISO date), `doi` and `isbn`. ISBN check digits are validated.
  [Query generates downloads](../query-engine/README.md#advanced-research).
- `GET /api/navigators/{id}/map` returns typed nodes and the reader's links.
  `POST /api/navigators/{id}/links` takes `origin` and `target` keys from the
  map, a `relation` (`related`, `supports`, `contradicts`, `answers`, `quotes`)
  and an optional `reason`. `DELETE /api/navigators/{id}/links/{link}` removes
  one. Deleted research removes dependent links. An unavailable discussion
  hides its node and every incident connection, including explanations.
- `POST /api/navigators/{id}/sharing` previews 1–100 reviewed `sources`.
  Give a new library `title` and `audience` (`invite`, `community` with
  `community_id`, or `public`), or pass an existing `library_id`. Repeat the
  selection by `PUT` with the returned `preview` signature. The server
  rechecks access, the audience and the exact snapshots before writing.
  A changed preview, duplicate V1 source or library over 500 references
  returns 409. Only the original URL and reviewed fields become a snapshot.
- `GET /api/libraries` lists visible libraries, pending invitations and
  boards owned by the viewer. `GET /api/libraries/{id}` rechecks access.
  `POST` there takes `action`: `invite`/`revoke` by `username`, `accept`,
  `leave` (also declines), `approve`/`remove` by reference `item`, `copy`
  with a new Navigator `name`, or `delete`. Community owners create member
  libraries. Accepted invitees and current community members can suggest
  references for owner approval. Only public libraries can be copied. Copies
  are independent private Navigators; sharing never copies subscriptions,
  notes, annotations, discussion bookmarks, maps, searches or collections.

## Community appearance

`2026_12_14_020000` adds one replaceable draft and immutable published
versions per board. Owners use `GET /api/communities/{slug}/appearance` to
read the current `revision`, draft, compiled preview and publication history.
`PUT` requires that revision (initially 0; stale requests return 409):

- `action=preset` starts a draft using `preset` `forum`, `magazine`,
  `gallery`, `journal`, `bulletin` or `showcase`.
- `action=save` replaces the draft with a validated design. `layout` holds
  three ordered widget lists. About, resources and sub-spheres are required.
  `ThemePanel` parses the optional HTML and CSS into bounded text, element
  and style tokens; selectors, source markup and scripts never run on a board.
- `action=publish` publishes the stored draft; `action=restore` publishes
  an earlier published `version` as a new revision. Both discard the draft.
  Board readers receive the compiled publication only. An invalid publication
  falls back to the standard layout. See the [editor and supported markup](../query-engine/README.md#community-appearance).

## Contributor history

`GET /api/contributors/{username}?page=1` lists up to 12 posts and replies
in reverse chronological order. Only contributions on threads visible in
discussion search qualify. Replies must also be available themselves. A
single query applies current membership and moderation rules before counting
and paginating. The response includes `viewer_id` (null for guests), the
requested `username`, `total`, `current_page`, `last_page` and `data`.

The same 404 covers unknown users, empty pages and users with no visible
contributions. Each reply has its own `id` and parent `post_id`. Private
Navigator activity, votes, account details and removed text are excluded.
Run the contributor reply index migration before updating Query.

## Thread and comment votes

`POST /api/votes` sets the authenticated user's vote explicitly:

```json
{"votable_type":"comment","votable_id":42,"value":1,"post_id":12}
```

- `votable_type`: `post` or `comment`; `votable_id`: a positive integer.
- `value`: `1` (upvote), `-1` (downvote), or `0` (remove the existing vote).
  Repeating the same value is a successful no-op, including repeated removals.
- Optional `post_id` binds the target to a thread. A mismatch returns 422.
  The Search UI proxy always supplies this from its route, ignoring browser input.
- Success returns `data.changed`, `data.viewer_vote`, `data.vote` (null after
  removal), and `data.votable` with `type`, `id`, `score`, `upvote_count` and
  `downvote_count`. Scores/counters change atomically under row locks.
- Authentication and private-community membership are required as applicable.
  Locked/removed posts and locked/removed comments reject writes with 423;
  missing resources return 404. Rate-limited requests return 429.
- `GET /api/posts/{post}` and every node in `GET /api/posts/{post}/comments`
  include `viewer_vote` (`-1`, `0`, `1`; `0` for guests/removed comments).
  Comment selections use one batched lookup for the whole tree. These reads and
  vote responses use `Cache-Control: private, no-store`.

Clients should retry an uncertain write with the **same explicit value** and
apply only confirmed response totals. Authentication recovery requires a fresh
user action to vote; it does not replay the failed request.

## Account-backed onboarding

New API and web registrations set `onboarding_started_at`. The migration
`2026_10_27_000000_add_onboarding_progress_to_users` leaves existing accounts
unenrolled. Registration/login/refresh responses include `data.user.onboarding`;
`GET /api/auth/me` includes `data.onboarding`:

```json
{"welcome":true,"discuss":true,"vote":true}
```

Each boolean means **show this guidance**, not "step completed". Welcome remains
eligible until dismissed or a successful Search UI search. Discuss/vote guidance
also expires exactly seven days after enrollment. Completion timestamps are
private account fields; progress survives logout, token rotation and new devices.

`POST /api/auth/onboarding` accepts `{"step":"welcome"}` or
`{"step":"discuss"}` and returns the three booleans in `data`. It is authenticated,
write-rate-limited, idempotent and account-scoped. It rechecks the token under the
account row lock, coordinating with password reset/deletion and voting. Unsupported
steps (including `vote`) return 422. Existing unenrolled accounts remain unchanged.

Only a successfully committed nonzero post/comment vote completes voting guidance,
within the vote transaction. Failed/rejected votes and zero-value removals do not
complete it; removing a previously saved vote never reopens guidance. Responses
and the Search UI's `/onboarding` gateway are private and non-cacheable.

Deploy the forum migration before serving this version. See
[Search UI Progress and Next Steps](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FMiFolyo%20-%20Search%20UI%20Progress%20and%20Next%20Steps) for browser
behavior, rollout and local verification.

## Interests and topic discovery

The launch taxonomy is Reference, Journalism, Technology, Science, Creative,
Writing, Photography, and General, with lowercase slugs in `config/topics.php`.
After migrating, run `php artisan db:seed --class=TopicCommunitySeeder --force`.
This seeder creates missing communities without demo accounts/content and preserves
existing names, ownership, visibility and counters. Keep the Search UI's taxonomy
configuration in sync. Interests never create community memberships.

`POST /api/auth/register` optionally accepts an `interests` list; omission or `[]`
skips it. `PUT /api/auth/interests` requires the list, with zero to three unique,
recognized slugs. It replaces the current account's preferences under a row lock
and rechecks the active token/expiry. `GET /api/auth/me` returns `data.interests`
(`[]` for existing accounts without preferences). Saves and suggestions are
private/no-store. Login elsewhere retains preferences while rotating the token.
Interests are hidden from public user/author serialization and included explicitly
in authenticated registration/login/refresh and current-account responses.

`GET /api/threads/suggestions` defaults to saved interests or all launch topics.
Optional `topic` selects one approved slug, and `page` is 1–10000. Results are
public, non-NSFW, non-removed, published source-linked threads, even for readers
with private memberships. Sort: reply count, score, publication time, ID descending;
12 results per page. The usual thread representation is accompanied by
`meta: {topics, personalized, total, current_page, last_page}`. An empty list is
distinct from a failed request. See
[the onboarding API contract](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FMiFolyo%20-%20Search%20UI%20Progress%20and%20Next%20Steps).

## Search UI account lifecycle

Set `SEARCH_UI_URL` to the public Search UI origin, e.g. `https://search.example.com`
(no path, credentials, query or fragment), and configure a working Laravel mail
driver. The internal `SEARCH_API_BASE_URL` is a separate setting. SMTP connections
use `MAIL_TIMEOUT` (default 3 seconds); the browser gateway timeout must accommodate
mail delivery. The isolated Search UI staging stack uses a local Mailpit inbox.

- `POST /api/auth/forgot-password`: `email`, optional local `return_to` (maximum
  2048 characters). Existing, unknown and broker-throttled addresses return the
  same generic **202** response. Mail uses the configured origin rather than the
  request Host. Missing public-origin configuration or failed transport returns
  **503**; a transport failure rolls back reset-token creation, allowing a retry.
- `POST /api/auth/reset-password`: `email`, the emailed 64-character hex `token`,
  `password`, `password_confirmation`. Passwords require at least 8 characters.
  Success returns **200** with `reset: true`; invalid/expired/consumed links return
  **422** with a generic token error. Broker expiry is 60 minutes and request
  cooldown 60 seconds by default (`config/auth.php`). Tokens are hashed in storage.
- Reset consumes the token once, rotates the remember token, revokes the API
  token and deletes database-backed forum sessions. Login, token refresh,
  password reset and deletion coordinate on the account row; stale refresh or
  logout requests cannot resurrect or remove a subsequently issued token.
- `DELETE /api/auth/account`: `password` plus accepted `confirmation`. Success is
  **200** with `deleted: true`; wrong password/missing confirmation is **422**.
  The transaction rechecks the current API token and password, removes identity,
  reset tokens, sessions and votes, and recomputes affected vote/member totals.
  Posts/comments remain with a null author. Concurrent voting uses the same
  account → parent post → comment lock order. The legacy web profile deletion and
  password reset also use this shared lifecycle service.

The Search UI exposes CSRF-protected forms at `/forgot-password`, `/reset-password`
and `/account`. Reset secrets are encrypted in the server session after a clean-URL
redirect; only a per-form identifier reaches the reset form. Successful reset
requires a fresh sign-in and retains the validated reading destination/drafts.
Account deletion clears the browser session. Neither flow automatically replays
a discussion action. Private account/recovery pages use `no-store` and
`Referrer-Policy: no-referrer`.
