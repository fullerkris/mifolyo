# Managed production application releases

This implements the deployed topology selected in the
[release plan](production-release-plan-2026-11-30.md). Runtime acceptance is recorded
separately from the offline contract/failure-path checks.

## Configuration and preflight

Requirements: Docker, Compose **2.30+**, Python **3.11+**, Git for builds, and curl.
The first candidate targets `linux/amd64`. The application project remains
`mifolyo-production`; rehearsal projects use `mifolyo-production-rehearsal-*`.
The eight existing volume names are retained.

Keep `compose.env` and the five raw service files outside the checkout. Start with
`scripts/docker/production.env.example` and `production-env-examples/` only for a
new installation. Retain existing keys and credentials on an upgrade. Raw service
files contain literal values, without shell quoting or interpolation. MongoDB
Query credentials are URI-encoded in `query.env`, and literal in `mongo.env`.
`MONGO_QUERY_AUTH_DB` matches the existing URI's `authSource` (`moogle` or `admin`).
For older split configuration, add the initializer's query username/password/auth
database using the existing read-only credentials before taking the recovery
backup; existing volumes are unaffected.
Fresh initialization creates the read-only `moogle` query user and the separate
`mifolyo` PostgreSQL role; initializers run only on empty volumes.

```bash
export MIFOLYO_PRODUCTION_ENV_FILE="$HOME/mifolyo-production/config-20261108/compose.env"
bash scripts/production.sh config
bash scripts/production.sh status
```

`config` prints only the selected project, origin, port and platform. Ambient
Compose file/project/profile overrides are rejected. Application image and port
values come from the selected Compose environment file. Changed configuration
during a command fails closed. Select alternate rehearsal targets explicitly:

```bash
bash scripts/production.sh --env-file /absolute/rehearsal/compose.env \
  --project mifolyo-production-rehearsal-local config
```

Each project publishes only its gateway HTTP port on loopback. Production HTTPS
is terminated by Tailscale Serve. A rehearsal may use a `.localhost` HTTPS origin
and a separate local TLS proxy; cookies remain Secure and encrypted in Redis.
Forum jobs remain synchronous. SMTP delivery is a separate configuration task.

## Build and deploy

Commit the candidate before building. `build` refuses a dirty source tree, uses
the repaired lockfiles and pinned build bases, and labels both FPM images with the
exact Git revision. Keep the build logs, image IDs, image exports and checksums.
PHP extensions compile with four workers in reusable layers before the revision
label is applied. Allow sufficient build time when emulating AMD64 on ARM64.
The image normalizes source read/traverse permissions so a checkout created with
a restrictive umask remains readable by the non-root PHP and asset processes.
Independent Redis restoration waits for the temporary RDB-loading server to be
ready before enabling AOF and verifies that its rewrite completes.
The existing GitHub pipeline-image release workflow is not the application build.

```bash
bash scripts/production.sh build
bash scripts/production.sh check
bash scripts/production.sh manifest --receipt /absolute/evidence/previous.json
bash scripts/production.sh stop-app
bash scripts/production-backup.sh --quiesced --directory /absolute/backups
bash scripts/production.sh up --receipt /absolute/evidence/candidate.json
bash scripts/production.sh check-public
```

On a fresh installation omit the previous-release capture and pre-change backup.
Images must already be available locally before `up`. All image IDs, source
labels, application/asset pairing and topic contracts are checked before writers
stop. Infrastructure replacement is rejected; datastore upgrades need their own
procedure. The operator then:

1. Stops gateway and both applications, retaining data volumes.
2. Starts/authenticates stores without recreating existing store containers.
3. Runs Forum migrations and idempotent `TopicCommunitySeeder` with the candidate.
4. Recreates asset jobs, removes stale public files and verifies actual exits.
5. Starts Forum and verifies migrations, topics and its API.
6. Starts Query and gateway; checks health, Mongo/Redis access and asset manifests.

A failed migration, seed, asset refresh or readiness check leaves applications
stopped. Fix the failure and rerun, or use the previous manifest. Mutating commands
and backups are serialized per operator/project. Keep the external ingress in
maintenance until `check-public` and the product journeys pass.

`check-public` validates the configured HTTPS origin using normal certificate
verification. `check` validates the loopback/internal deployment. Browser journeys,
data preservation, backup restoration and running-source comparisons are separate
release evidence.

## Backup and independent restoration

The backup wrapper accepts `--env-file` and `--project` as well as
`MIFOLYO_PRODUCTION_ENV_FILE` and `MIFOLYO_PRODUCTION_BACKUP_DIR`.

Each protected backup directory includes:

- `mongo.archive.gz`: the retained `moogle` namespace.
- `forum.dump`: custom-format `mifolyo_forum` dump.
- `redis.rdb`: Redis snapshot, including sessions.
- `config.private.tar.gz`: external configuration and selected Compose file.
- Image/source manifest, checksums, dump logs and the final `COMPLETE` marker.

A quiesced backup requires the gateway/app writers stopped. It assumes any
external index writers are also paused. Online backups are explicitly marked
store-level, not cross-store atomic. Failed captures retain partial files and
never receive a completion marker. Protect the backup like the configuration.

To restore, copy the five raw service files from the protected archive to a new
configuration directory. Create a new `compose.env` selecting the captured
datastore images, an unused project and an unused loopback port. Preserve all
application keys and credentials. The restore verifies all payloads and exact raw
configuration bytes before starting any stores.

```bash
bash scripts/production.sh --env-file /absolute/restore/compose.env \
  --project mifolyo-production-rehearsal-restore restore /absolute/backups/production-TIMESTAMP
bash scripts/production.sh --env-file /absolute/restore/compose.env \
  --project mifolyo-production-rehearsal-restore up --receipt /absolute/evidence/restored.json
```

Restoration refuses the source project and any existing target containers/volumes.
Mongo/PostgreSQL data is restored into fresh storage; roles come from the preserved
initialization configuration. Redis converts the captured RDB to an AOF in an
isolated one-shot before the normal authenticated server starts. Compare data,
roles, account preferences and a real session after restoration. Checksums alone
do not establish that recovery works.

## Application rollback

Keep previous images locally and retain their manifest. Rollback uses exact image
IDs from that manifest, regenerates matching assets, and repeats readiness checks:

```bash
bash scripts/production.sh rollback /absolute/evidence/previous.json \
  --receipt /absolute/evidence/rollback.json
bash scripts/production.sh up --receipt /absolute/evidence/returned-to-candidate.json
```

Rollback retains the additive onboarding/interests columns and all writes. It does
not execute migration `down()` methods. A database restore has a separate write-loss
boundary and uses the independent-restore procedure above. No managed command
removes deployment volumes.

## Offline verification

```bash
python3 -B -m unittest discover -s scripts/tests -p test_production_release.py -v
bash -n scripts/production.sh scripts/production-backup.sh scripts/docker/production-postgres-init.sh
```

These tests render real Compose configuration with synthetic secrets and exercise
maintenance/backup/restore failure boundaries with stubs. Real-service rehearsal
is required by P2 of the release plan.
