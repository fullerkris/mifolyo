# Dependency repair recreation environment

This local harness prepares the shared dependency repair from published main.
It mounts the complete repository so repository-relative canonicalization fixtures
remain available to both PHP services. Run commands from the repository root.

## Start and resume

```sh
docker desktop start
docker compose --project-name mifolyo-dependency-repair-20261128 \
  --file scripts/docker/dependency-repair.compose.yml build tools
docker compose --project-name mifolyo-dependency-repair-20261128 \
  --file scripts/docker/dependency-repair.compose.yml \
  up --detach --wait --wait-timeout 120 mongo redis
```

The isolated Compose project owns its test database, network and dependency
caches. MongoDB and Redis publish automatically allocated loopback-only ports.
Inside the tools container they are available at `mongo:27017` and `redis:6379`.
Discover the host ports with:

```sh
docker compose --project-name mifolyo-dependency-repair-20261128 \
  --file scripts/docker/dependency-repair.compose.yml port mongo 27017
docker compose --project-name mifolyo-dependency-repair-20261128 \
  --file scripts/docker/dependency-repair.compose.yml port redis 6379
```

The tools image supplies PHP 8.4.27, MongoDB extension 1.21.0, Composer 2.10.3,
Node 22.18.0, Python, a C compiler for Go race tests, and govulncheck 1.7.0.
Go 1.26.10 is the default for measuring the existing baseline.
Go 1.26.11 is installed separately at `/opt/go-patched/bin/go`.
`GOTOOLCHAIN=local` prevents implicit compiler changes.

## Run service commands

For example, check the Query Engine's existing locked dependencies:

```sh
docker compose --project-name mifolyo-dependency-repair-20261128 \
  --file scripts/docker/dependency-repair.compose.yml \
  run --rm --no-deps -T --workdir /workspace/services/query-engine \
  tools composer audit --locked
```

For the repaired compiler, select it explicitly:

```sh
docker compose --project-name mifolyo-dependency-repair-20261128 \
  --file scripts/docker/dependency-repair.compose.yml \
  run --rm --no-deps -T --workdir /workspace/services/spider \
  --env PATH=/opt/go-patched/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
  tools go version
```

The baseline compiler assertions and dependency files are updated in their
respective repair steps. The environment exposes the existing
`QUERY_MONGO_INTEGRATION_URI`, `PAGERANK_MONGO_INTEGRATION_URI`, and
`SPIDER_REDIS_INTEGRATION_ADDR` test variables.

PHP test setup uses an ignored `.env` copied from each service's `.env.example`.
The PHPUnit configurations supply testing-only application keys and settings.
Install dependencies into this worktree with Composer and npm before testing.

Stop the isolated services while retaining their volumes and caches:

```sh
docker compose --project-name mifolyo-dependency-repair-20261128 \
  --file scripts/docker/dependency-repair.compose.yml stop mongo redis
```

## Step 1 evidence

The November 28 recreation starts at main
`9a5b7625c640c6a4d3678378aed1549821a429b3`, on
`fix/shared-dependency-audits-recreated-2026-11-28`.
Its worktree is `/Users/kfuller/Documents/Git_Projects/mifolyo-dependency-repair`.

Durable command logs, exit-code receipts and the step checkpoint are retained
under `/Users/kfuller/Documents/MiFolyo-Backups/20261128T205038Z-dependency-recreation/`.
The Obsidian **MiFolyo - Dependency Repair Recreation - 2026-11-28** note records
the checkpoint commit, recovery bundle, measured checks and next action.

This Mac's containers run Linux/ARM64. Hosted Linux/AMD64 verification is a
separate integration checkpoint. Baseline audit failures establish the input to
the repair; they are not a successful remediation result.

### Measured readiness — 2026-11-28

| Check | Result |
|---|---|
| Tooling image build and exact tool versions | Pass |
| MongoDB and Redis health plus write/read/delete probes | Pass |
| Fresh Forum/Query Composer installs, strict validation and platform checks | Pass |
| Forum baseline suite | 154 tests, 899 assertions; no failures or skips |
| Query baseline suite, including MongoDB integration | 116 tests, 934 assertions; no failures or skips |
| Query clean npm install and production build | Pass |
| PageRank race suite, including MongoDB integration | 14 top-level tests; no failures or skips |
| Spider's targeted Redis integration test with race detector | Pass; no skips |

All five baseline dependency gates reproduce failures:

- Forum Composer: 14 advisories across six packages.
- Query Composer: 15 advisories across seven packages.
- Query npm: one high-severity `follow-redirects` finding.
- PageRank: reachable Go advisories `GO-2026-6859` and `GO-2026-6865`.
- Spider: reachable Go advisory `GO-2026-6859`.

The Go scans also retain their informational package/module findings.
`govulncheck -json` returns zero even when it emits vulnerability findings;
the retained JSON was converted through `govulncheck -mode=convert -show=verbose`,
which returns the actual failing gate status (3 for both services).

Fresh Symfony advisories published November 25 expand the recorded November 15
PHP repair. HttpKernel, Routing and Mailer now require at least 8.1.12 for Forum
and 7.4.24 for Query, according to the captured affected-version ranges. The next
steps must use fresh dependency resolution and audits to establish final versions.
The original 19-file repair inventory is a starting reference for that review.

Step 1 adds only this runbook and its two tooling files. The ten fingerprinted
application dependency manifests/lockfiles retain their starting hashes.
