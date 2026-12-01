# Production-source reconciliation and operator-release plan

Plan date: **2026-11-30**; source capture and checks: **2026-12-01 UTC**.

**Decision:** use the deployed application topology as the integration target,
and complete a **local operator rehearsal first**. The owner selected both
options during this reconciliation. Implementation and the new production-topology
rehearsal are the next work package.

## 1. Baseline and evidence

| Input | Exact revision / observation |
| --- | --- |
| Integrated main | `78602b809f329e545f281d881cb7e6b6954ca44d`, tree `a3a878ba0323c535270d003a3d8b241f1a2449a5` |
| Production checkout | `/home/moogleMain/mifolyo`, branch `main`, HEAD `e8a0a415ac2b370319cd57f4c5262ce616a536fb`, nine deployment/documentation changes |
| Preparation PR #34 | `d37fe91d49e3a59392401a38d1300b434c9fdfe7`; all nine preparation files still match original `6adde2c1ecd79f36f86f1bf53a5414a060f5ee89` |
| Startup branch | `feature/environment-startup-scripts`, `5de41fa19e82ac673cf77e988d193a476d12f4e8`, 15-path increment |

The owner-approved SSH export contains exactly the nine changed host source
files. Every exported byte matches an independently collected remote SHA-256
inventory. Git HEAD/status were stable across the export. All eight production
containers name the exported Compose path in their source labels; the two
application/asset image-ID pairs match. Selective image metadata identifies the
existing infrastructure images as AMD64, with MongoDB 7, PostgreSQL 16 and Redis 7
tags. Application tags remain `20261108-e8a0a41`.

These observations establish checkout provenance and container metadata.
Running application-file hashes, current migration state, health, backup freshness
and restore results still require the release preflight.

See the [source manifest](evidence/production-source-reconciliation-2026-11-30/source-manifest.json).
Exact exports, diffs, command logs and recovery are retained at:

```text
/Users/kfuller/Documents/MiFolyo-Backups/20261201T013202Z-production-source-reconciliation/
```

Input recovery: `reconciliation-inputs.bundle`, SHA-256
`8194e9c971ec23a4f2bbe20f2fecc4846cf8ffc35ad0903d3c2af425903b98c8`.
Independent bare restore, full fsck and all three input-tree comparisons pass.
The host-only source bytes are separately retained in `sources/deployed/` and
`reports/deployed-source-export.json`; the Git bundle alone does not contain them.

## 2. Reconciliation findings

| Contract | Deployed source | PR #34 preparation | Startup branch |
| --- | --- | --- | --- |
| MongoDB/index | Private, project-owned MongoDB 7; restored `moogle` database and read-only query account documented in host runbook | External `MONGO_NETWORK`, retained index outside application Compose | New MongoDB 8; `mifolyo_index` and new initialization credentials |
| PostgreSQL | Separate administrator and `mifolyo` application role; `mifolyo_forum` | Same initializer | `POSTGRES_USER=mifolyo` creates the initial administrator on a fresh volume |
| Configuration | External `compose.env` plus raw `query/forum/mongo/postgres/redis.env` files | Similar split files plus `backup.env` | One interpolated `.env.production`, different variable names |
| Ingress | `gateway`, loopback **18080**, Tailscale HTTPS; internal Forum listener 8080 | Same Caddy bytes and port | `caddy`, loopback **18090** default; different Caddy rules |
| Images | Shared production PHP-FPM Dockerfile, release-tagged apps; required infrastructure image variables | Same PHP Dockerfile; floating infrastructure tags | Generic Query Dockerfile plus separate Forum production Dockerfile |
| Queue | Forum `sync`; no worker needed for that connection | `sync` | Database queue and dedicated `moderation,default` worker |
| Lifecycle | Six-line Compose wrapper; operator supplies migration/initialization sequence | Runbook commands | Validated commands; pull/image checks before stop; migration and one-shot exit checks |
| Assets | Matching app/asset images; copy overlays existing files | Same | Clear and refresh assets, explicitly inspect exited asset jobs |
| Backups | Host script: Mongo, Forum PostgreSQL, Redis and private configuration; lock, integrity checks and `COMPLETE` marker | PostgreSQL-only backup container | No included backup implementation |
| Initial communities | General only, `firstOrCreate`, no demo accounts | General-only seeder, `firstOrCreate` | No production topic seed |

Three deployed files exactly match PR #34: the PHP Dockerfile, PostgreSQL
initializer and Caddyfile. Their Compose files differ. Both shared deployed/startup
files differ; all three shared preparation/startup files differ.

Each published branch merges mechanically with current main. Combining the two
published branches produces **three add/add conflicts**: Compose, Caddy and the
environment example. A clean individual merge therefore does not establish a
compatible production deployment.

Additional implementation consequences:

- Both existing production initialization paths create only General. Main now
  requires the idempotent **eight-topic** seeder.
- The host has 16 migrations in its historical operational record; main adds
  **two** nullable-field migrations. Inspect actual migration status before an
  upgrade rather than assuming that historical count is current.
- The host wrapper does not implement the startup branch's failure handling.
  Its plain asset copy can retain files removed from a later release.
- Retain synchronous Forum jobs initially. Adding a database worker is an
  independent behavior change, not a fix for the current synchronous connection.
- The deployed raw environment format requires **Compose 2.30.0+**. The startup
  helper's 2.24 minimum must be raised when adapted to this configuration
  ([Docker reference](https://docs.docker.com/reference/compose-file/container-spec/#format)).
- The existing backup script fixes its Mongo namespace to `moogle`. A silent switch
  to the startup branch's `mifolyo_index` would also break backup coverage.

### Verification performed for this comparison

| Check | Result and scope |
| --- | --- |
| Exact host export | 9/9 file hashes and modes preserved |
| Preparation continuity | 9/9 files match historical preparation commit |
| Compose rendering | 3/3 variants pass using synthetic configuration, Compose 5.1.3 |
| Ports/image pairing | All rendered variants publish only loopback ingress and pair application/asset images |
| Source syntax | Eight shell files pass `bash -n`; four PHP files pass `php -l` |
| Startup branch regressions | **15/15 pass**, unchanged `5de41fa` source; configuration/failure-path tests use lifecycle stubs |
| Merge analysis | Two clean individual merge trees; three expected conflicts between the published branches |
| ShellCheck | Not repeated: executable unavailable on this Mac |

No new application or database runtime acceptance is inferred from configuration
rendering or stubbed tests.

## 3. Selected release contract

The first candidate is an **application-only maintenance release** based on green
main `78602b8`, plus the reviewed reconciliation implementation:

- Keep project `mifolyo-production`, existing volume identities, MongoDB 7/`moogle`,
  PostgreSQL 16/`mifolyo_forum`, Redis 7 and the separate app/admin roles.
- Keep the external split configuration layout, application keys, sessions,
  existing credentials, `gateway`, production port 18080 and private HTTPS origin.
- Use the deployed infrastructure digests recorded in the source manifest for the
  first rehearsal. Validate their target-platform availability before building.
- Build both production PHP-FPM applications from the exact candidate commit and
  repaired lockfiles; record base-image identities, target `linux/amd64`, build logs,
  image IDs and exported-image checksums. Resolve and freeze image identity before
  stopping writers. Application and asset jobs must use the same verified images.
- Preserve the deployed backup coverage and separate configuration directory.
  Adapt the startup branch's argument/configuration validation, failure propagation,
  image preflight, migration ordering, explicit asset exit checks and readiness.
- Use **Forum migration → `TopicCommunitySeeder` → Forum/API readiness →
  Query/assets readiness → ingress acceptance**. Check both services'
  `config/topics.php` contracts match.

Production scripts have not yet been integrated into main. Import only the
selected deployment implementation and adapted tests into a new implementation
increment; preserve current onboarding-aware staging code. Keep PR #34 as provenance
until that replacement is reviewed, then propose superseding it. Treat startup
`test-env.sh` integration as separate local-development work.

### Release automation

The current [Release Docker Images workflow](../.github/workflows/build-docker-images.yml)
is triggered by `release.published`, including prereleases. Its seven-image matrix
contains pipeline services and excludes **both Query and Forum**. The Indexer has a
redistribution gate; other matrix images can publish independently. Non-prereleases
also enable the server-copy job after successful builds.

For the operator rehearsal, use locally built/exported, source-bound application
images and an application release manifest. Do not use a GitHub release or
prerelease as a rehearsal trigger. A future app-specific publication workflow needs
its own reviewed change. C0/native calibration, crawling, pipeline activation and
Indexer distribution retain their existing decisions.

## 4. Ordered delivery packages

| Package | Work and deliverable | Exit evidence |
| --- | --- | --- |
| P0 — Source reconciliation | **Complete:** export, provenance, three-way comparison and owner-selected contract | Source manifest; comparison logs; input recovery bundle |
| P1 — Implement candidate | Import selected deployed files; adapt managed lifecycle/config validator and backup tooling; add topic-seed ordering; parameterize rehearsal project/port/configuration | Focused diff, failure-path tests, Compose validation, syntax/style and candidate commit/bundle |
| P2 — Local operator rehearsal | Fresh synthetic deployment, old-schema upgrade, persistence, failure recovery, backup/restore and application rollback using production FPM images | Exact source/image bindings, all acceptance cases below, retained logs/screenshots, recovery bundle |
| P3 — Review and production preparation | Publish candidate PR, owner review, exact-head CI and merged-main verification; assemble immutable application release manifest | Reviewed source and images; current host preflight; measured backup/restore and maintenance plan |
| P4 — Production application release | Schedule a maintenance window, execute the validated application sequence, verify private HTTPS and product journeys | Deployment receipt, readiness/journey evidence, actual image/source/asset identities, rollback assets |
| P5 — Invitation readiness | Resolve SMTP, beta scope/access, moderation/policies, founder content and cohort measurement | Separate first-invitation acceptance decision |

P1 is the next implementation task. P2 is the selected next milestone; production
execution and invitations follow their own acceptance. Separate-server testing
and real-provider SMTP remain deferred by the owner. A local mail sink can verify
failure/recovery behavior during P2.

### P1 implementation details

1. Put the deployed Compose, PHP Dockerfile, Caddyfile and PostgreSQL initializer
   under version control with their source-manifest provenance. Add external-config
   examples containing placeholders and the missing fresh-fixture Mongo read-only
   role initialization. Fresh-volume initialization must not reset existing users.
2. Establish one documented managed deployment command. Preserve the existing
   `MIFOLYO_PRODUCTION_ENV_FILE` contract and backup-script integration; explicitly
   select project/file/environment and reject ambient Compose target/profile
   overrides. Permit a named rehearsal project and alternate loopback port.
3. Validate resolved configuration without emitting credentials. Check Compose
   2.30+, role/database names, origin/port, required app keys, private store ports,
   image identities and app/asset pairing. Existing host credentials are inputs,
   not an invitation to rotate or replace them.
4. Preflight all images before maintenance. Stop app writers, run both outstanding
   Forum migrations, then seed topics with the candidate Forum image. A failed
   migration or seed must prevent new application/asset startup.
5. Refresh only the candidate asset volumes while ingress is stopped, remove stale
   public assets, recreate one-shots, check their actual exit codes and verify
   manifests. Retain prior app images and assets for rollback.
6. Check actual migration completion, the Forum API, Query/Mongo read access,
   Redis-backed session persistence and application readiness. Keep Forum jobs
   synchronous and exercise report/moderation follow-up in that mode.
7. Preserve backup locking, all four payload classes and explicit completion
   markers. Make rehearsal paths/project configurable; record exact images/source
   alongside backups. Integrity checks and `pg_restore --list` do not replace a
   restore into independent storage.

## 5. P2 operator-rehearsal acceptance

Use new project-scoped local volumes, synthetic data/credentials and an alternate
loopback port. Reproduce the **MongoDB 7** and **production FPM** contract; the prior
54-journey staging result uses a different deployment definition. Exercise Secure
cookies through a local TLS fixture with an isolated hostname, preserving the
production session settings.

| Case | Required result |
| --- | --- |
| Fresh start | All stores authenticated; Forum migrations and eight topics present; no demo accounts from production seeding; both apps and assets ready |
| Upgrade from old application | Start the `e8a0a41` schema with fixture accounts/content; apply the two additive migrations using candidate code; preserve old-account unenrolled state, account IDs, content and sessions |
| Repeated deployment/seed | No duplicated topics; existing names, owners, privacy, counters and discussions preserved |
| Core journeys | Search/image/source → discussion → register/sign in → thread/reply/vote; exact-search return; new onboarding, interests edit/clear, topic suggestions and guidelines; desktop/mobile and key no-JavaScript paths |
| Moderation and privacy | Report and authorized moderator action; hidden/private content stays excluded; no public author-interest leakage |
| Persistence | Stop/resume preserves Forum counts, account preferences and a real encrypted Redis session marker |
| Least-privilege data access | Query reads the fixture `moogle` index; its credentials cannot write to it |
| Failure propagation | Missing image/invalid config stops before maintenance; migration/seed/asset failures prevent candidate startup; Forum/Mongo/Redis outage surfaces accurately and recovery succeeds |
| Image/assets | Running source hashes bind to candidate; both app/asset pairs match; asset manifests match images; removed assets are not still served |
| Backup/restore | Full synthetic backup checks pass; independent restore of Mongo/Forum/Redis/configuration; counts, selected content, roles and session marker match |
| Application rollback | Previous application and matching assets can run against the additive upgraded schema; preserve new data; demonstrate return to the candidate |
| Target architecture | Production `linux/amd64` images build and run the required smoke/upgrade checks; record emulation versus native execution |

The two new migrations are
`2026_10_27_000000_add_onboarding_progress_to_users` and
`2026_10_27_010000_add_interests_to_users`. Their `down()` methods remove user data.
Prefer a tested image/asset rollback retaining additive columns. A database restore
is a separate recovery action with a stated write-loss boundary, not an automatic
response to application failure.

## 6. Production preparation and rollback

After P2 and review:

1. Capture current container/source/image bindings, volume names, schema state,
   backup timer results, capacity and health. The November 11 operational record
   is useful history, not fresh release evidence.
2. Assemble a manifest containing source commit/tree, Compose/Caddy/script hashes,
   target platform, both app images, infrastructure digests, migration/topic
   expectations, asset hashes and the previous release manifest. Keep live
   configuration separately protected; record a reference rather than values.
3. Agree the maintenance window and recovery target from measured rehearsal
   timings. Stop application writers for the matched pre-change capture. Verify
   backup completion/restoration and keep the outgoing images/assets available.
4. Apply the rehearsed migration/seed sequence, verify Forum first, then Query and
   assets; restore ingress and validate private HTTPS, existing-account login and
   new-account onboarding. Record the actual commit, image IDs and outcomes.
5. If readiness or core journeys fail, stop further writes and use the rehearsed
   image/asset rollback. If schema/data recovery is necessary, explicitly identify
   writes since the backup before selecting a database restore.

Owner review remains required before merging the implementation PR. The release
window, current host/backup acceptance and production execution are P3/P4 decisions.

## 7. Invitation readiness after the operator milestone

Carry forward the existing roadmap's BETA-01–07 work:

- Decide the first invitation's feature scope and distinguish implemented forum
  post/comment votes from proposed page-quality voting/ranking.
- Configure real account email and verify reset delivery/HTTPS links.
- Name the moderator, escalation/appeals route and support channel; verify the
  agreed privacy, retention and account-deletion behavior.
- Choose the tailnet access process for the initial 5–10 trusted users.
- Founder-seed genuine conversations across the eight approved topics, then gather
  search-to-discussion completion, friction, return-visit and moderation evidence
  before expanding the cohort.

These remain planned acceptance work. C0 runtime/native calibration is paused.
PR #35 and documentation-cleanup PR #36 need separate reconciliation; preserve
newer onboarding/release records before applying historical documentation deletions.
