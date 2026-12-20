# Project documentation

Obsidian is the primary home for MiFolyo's plans, delivery status, runbooks and
evidence. Service READMEs describe the code. `docs/` holds the migration ledgers
and the project illustration.

## Current status

Open these notes in the **MiFolyo** vault, or read their vault-relative paths
through MCPVault:

- [Current Delivery Status](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FMiFolyo%20-%20Current%20Delivery%20Status)
- [Evidence Index](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FEvidence%2F00%20-%20Evidence%20Index)
- [Master Roadmap](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FMiFolyo%20-%20Master%20Roadmap)
- [C0 Source and Native Runtime Handoff](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FCrawler%20-%20C0%20-%20notes%20and%20reports%2FMiFolyo%20-%20C0%20Native%20Runtime%20Admission%20-%202026-10-17)
- [Search UI Progress and Next Steps](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FMiFolyo%20-%20Search%20UI%20Progress%20and%20Next%20Steps)
- [Production Source Reconciliation and Release Plan](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FMiFolyo%20-%20Production%20Source%20Reconciliation%20and%20Release%20Plan%20-%202026-11-30)

These active notes supersede status/ownership statements in the dated repository
snapshots. Historical imports and evidence are records of their own checkpoints.

## Runbooks

- [Spinup Guide](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FDocumentation%2FSpinup%20Guide)
- [Production Operator Runbook](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FDocumentation%2FProduction%20Operator%20Runbook)
- [Search UI Local Staging](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FDocumentation%2FSearch%20UI%20Local%20Staging)
- [Environment Boundaries](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FDocumentation%2FEnvironment%20Boundaries)
- [Dependency Repair Recreation](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FMiFolyo%20-%20Dependency%20Repair%20Recreation%20-%202026-11-28)

Commands in these notes run from the repository root unless stated otherwise.

## Finding evidence

Open `Projects/MiFolyo/Evidence/00 - Evidence Index.md` in the **MiFolyo**
vault or through MCPVault. For an original path such as `docs/evidence/…`,
prepend `Projects/MiFolyo/Documentation/` in the vault. Use a file manager
for formats that Obsidian hides.

The [evidence ledger](docs/vault-migration-evidence-2026-12-20.json) records
1,664 files from `efd5b0e` and 112 historical Markdown files from `0ba792c`.
Each entry identifies the source revision, path, byte count and SHA-256.
For example, to check the December 8 integration record without a vault:

```sh
git show efd5b0ed07b3148701f2f1b6d9fb56f8ab59d9e4:docs/evidence/m4-c0-current-main-2026-12-08/integration.json | shasum -a 256
```

Keep new test output in a private working directory. After checking for secrets
and session data, archive the results in the vault and link them from the
evidence index. There is no automatic synchronization.

## Archives and historical replay

The [migration index](obsidian://open?vault=MiFolyo&file=Projects%2FMiFolyo%2FArchive%2FArchive-GitHub%20Docs%2F2026-12-05%2F00%20-%20Migration%20Index)
and [path/hash ledger](docs/vault-migration-2026-12-05.json) locate all 187 preserved
path/content versions, including the original checkout's uncommitted documents
and three additional versions from PR #36's older head.
Exact copies were read back through MCPVault before removal.

The additive [C0 path/hash ledger](docs/vault-migration-c0-2026-12-08.json)
maps another 26 historical Markdown versions from candidate `0ba792c` to their
existing exact-byte vault archive. Its 286 non-Markdown evidence files are
included in the evidence ledger. These dated reports describe the preserved
candidate; the [December 8 integration record](https://github.com/fullerkris/mifolyo/blob/efd5b0ed07b3148701f2f1b6d9fb56f8ab59d9e4/docs/evidence/m4-c0-current-main-2026-12-08/integration.json)
binds fresh 338-test Linux offline runs under umasks 022/077, source continuity
and protocol checks.

Historical documentation links use immutable Git revisions. Paths inside
evidence, planning fixtures and review scripts refer to the original checkout.
Replay a record from its own source revision in a separate worktree:

```sh
git worktree add --detach /absolute/replay/path <recorded-source-commit>
git show <recorded-source-commit>:docs/<document>.md
```

The complete pre-migration main is
`2251430290adf2cbcbdde0f031c93da62569cfbc`. Its source tree and the vault ledger
provide recovery for documentation removed by this migration. Older cleanup
PR #36 was closed without merging on December 2 and reopened on December 5, 2026.
The owner selected this documentation migration as the updated PR scope and
squash-merged it on December 6 as `332d85b`, preserving all 233
`.opencode/agents/` definitions and the dependency repairs.

## Functional protocol

[Crawl Jobs V2 protocol](contracts/crawl-jobs-v2/protocol.md) remains a versioned,
exact-byte build/test input. It moved out of `docs/` without changing its contents.
Its SHA-256 is
`835e98db86e4d0cba224bc9fb9c3a3408514e4730d832773b7448f9b238a69c9`.

The sealed fixture's logical identifier is still `docs/crawl-jobs-v2.md`.
Generators and independent verifiers resolve that fixed identifier to the new
physical location; fixture-controlled filesystem paths are not accepted.
Existing digest vectors, Lua sources and generated bundle pins retain their bytes.
Internal historical references in the normative text resolve through the ledger
or their original revision.

```sh
python3 -B scripts/generate-crawl-jobs-v2-bundle.py --check
python3 -B scripts/verify-crawl-jobs-v2-digests.py
```
