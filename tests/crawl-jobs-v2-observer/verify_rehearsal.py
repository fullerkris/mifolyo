"""Check a copied offline exercise against a separately retained Linux manifest digest.

No daemon, actors, host admission or execution authority. Only read the closed
registry's names; never interpret paths or commands from a checksum file.
"""
import argparse
from collections import Counter
import os
from pathlib import Path
import re
import stat
import sys

from contracts import LIMITS, MAX_ARTIFACT, TRIALS, canonical, clock_ns, decode, digest, exact, integer, receipt, require, sha
from controller import Coordinator
from docker_backend import trial_admission
from image_build import source_files
from oracle_protocol import source_digest
from owned_resources import ACTORS
from rehearse_suite import CASE_NS, OFFLINE, ROOT
from test_owned_resources import fixture_scope
from test_runtime_admission import context, preparation
from test_trial_admission import trial_frames
from test_trial_runner import NegativeControls, monitor
from trial_runner import cleanup_receipt, confinement, failure_receipt, plan, timing
from watchdog import JOURNAL_BYTES, WatchState, journal_rows


def read_file(directory, name, limit):
    fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=directory)
    try:
        before = os.fstat(fd)
        require(stat.S_ISREG(before.st_mode) and before.st_nlink == 1 and 0 < before.st_size <= limit, "EXPORT_FILE")
        raw = os.pread(fd, limit + 1, 0)
        after = os.stat(name, dir_fd=directory, follow_symlinks=False)
        require(os.path.samestat(before, after) and after.st_nlink == 1 and
            before.st_size == after.st_size == len(raw) and before.st_ctime_ns == after.st_ctime_ns, "EXPORT_CHANGED")
        return raw
    finally:
        os.close(fd)


def manifest_digest(files):
    # Same order as LC_ALL=C sha256sum ./*.json ./*.jsonl, independent of locale.
    names = sorted(files, key=lambda name: (name.endswith(".jsonl"), name))
    return sha("".join(f"{files[name]}  ./{name}\n" for name in names).encode("ascii"))


def check_metrics(case, scope, metrics, events, snapshot):
    exact(metrics, ("bounds", "memory_peak", "held_receipt", "held_seen_ns", "oracle_cut_ns",
        "exit_observed_ns", "monitor_collected_ns", "monitor_sha256", "client"))
    held = metrics["held_receipt"]
    receipt(canonical(held), case_id=case, invocation_sha256=scope, artifacts_sha256=held["artifacts_sha256"],
        role="observer", sequence=0, previous=None)
    require(held["phase"] == "held" and held["payload"]["ordinal"] == plan(case)["ordinal"], "EXPORT_CUT")
    cut = {"receipt": held, "seen_ns": metrics["held_seen_ns"]}
    bounds = metrics["bounds"]
    witness = events["ACTUAL_END"]
    lower = witness["pre_witness_ns"]
    upper = clock_ns(metrics["oracle_cut_ns"], clock_ns(metrics["held_seen_ns"], lower))
    recalculated = timing(context(), bounds["arm_begin_ns"], {"lower_ns": lower, "upper_ns": upper},
        witness["dispatch_ns"], {"post_ns": witness["post_continuation_ns"]}, bounds["finished_observed_ns"])
    require(events["HELD"]["evidence_sha256"] == sha(canonical(cut)) and
        events["CLEANUP_REQUIRED"]["evidence_sha256"] == sha(canonical(metrics)) and
        canonical(recalculated) == canonical(bounds), "EXPORT_METRICS")
    # Rebuild the fixed fixture from the journal's owned identities. Do not
    # accept a self-consistent chain containing a different monitor digest.
    config = preparation()
    config["artifacts"]["oracle_worker_source"] = source_digest()
    frames = trial_frames(snapshot)
    peers = trial_admission(snapshot, config, context(), frames)
    require(events["ADMITTED"]["evidence_sha256"] == sha(canonical(peers)) and
        held["payload"]["identity_sha256"] == peers["target"]["identity_sha256"], "EXPORT_ADMISSION")
    raw = monitor(peers, frames)
    peaks = confinement(raw, peers, frames, recalculated, metrics["exit_observed_ns"], metrics["monitor_collected_ns"])
    encoded = b"".join(raw[role] for role in ACTORS)
    require(metrics["monitor_sha256"] == sha(encoded) and metrics["memory_peak"] == peaks, "EXPORT_MONITOR")
    return len(encoded)


def replay(case, invocation, result, journal, actors):
    rows = journal_rows(journal)
    require([r["kind"] for r in rows] == ["ready", *(["armed"] * 11), "triggered", "cleanup"], "EXPORT_EVENTS")
    state = WatchState(fixture_scope(case, invocation=invocation))
    scope = sha(canonical(state.scope))
    require(result["invocation_sha256"] == scope, "EXPORT_SCOPE")
    for row in rows[1:-2]:
        state.accept(row["payload"])
    ready = rows[0]["payload"]
    exact(ready, ("kind", "scope_sha256", "journal_identity_sha256", "pid", "session", "uid"))
    integer(ready["uid"])
    pid = integer(ready["pid"], 1)
    integer(ready["session"], pid, pid)
    require(ready["kind"] == "ready" and ready["scope_sha256"] == scope and
        ready["journal_identity_sha256"] == digest(result["journal_identity_sha256"]), "EXPORT_READY")
    require(sha(journal) == result["journal_sha256"], "EXPORT_JOURNAL")
    bindings = {key: result[key] for key in ("invocation_sha256", "journal_sha256", "journal_identity_sha256")}
    exact(rows[-1]["payload"], ("kind", "reason", "journal_intact", "result"))
    reply = rows[-1]["payload"] | {key: bindings[key] for key in ("journal_sha256", "journal_identity_sha256")}
    require(rows[-2]["payload"] == {"reason": reply["reason"]}, "EXPORT_TRIGGER")
    if case.startswith("F."):
        fault = result["loss"]
        expected = failure_receipt(state.current, fault, reply) | bindings | {"loss": fault}
        require(canonical(result) == canonical(expected), "EXPORT_LOSS")
    else:
        absence = cleanup_receipt(reply, state.current)
        exact(result, (*bindings, "case_id", "status", "receipts", "cleanup", "metrics", "totals",
            "evidence_kind", "execution_authorized", "runtime_evidence", "native_trials_run"))
        require(result["status"] == "REHEARSED" and result["case_id"] == case and
            result["evidence_kind"] == "simulated" and result["execution_authorized"] is False and
            result["runtime_evidence"] is False, "EXPORT_RESULT")
        integer(result["native_trials_run"], 0, 0)
        model = Coordinator(case, scope)
        events = {}
        for event in result["receipts"]:
            model.advance(event)
            events[event["kind"]] = event["payload"]
        require(not model.failed and model.phase == "ABSENCE_VERIFIED" and
            events["ABSENCE_VERIFIED"] == absence, "EXPORT_ABSENCE")
        metrics, cleanup = result["metrics"], result["cleanup"]
        monitor_bytes = check_metrics(case, scope, metrics, events, state.current)
        exact(result["totals"], ("bytes", "frames"))
        integer(result["totals"]["frames"], model.count + len(ACTORS), LIMITS["receipts"])
        integer(result["totals"]["bytes"], model.bytes + monitor_bytes, LIMITS["output_bytes"])
        exact(cleanup, ("begin_ns", "end_ns", "journal_sha256"))
        begin = clock_ns(cleanup["begin_ns"], clock_ns(metrics["monitor_collected_ns"]))
        require(cleanup["journal_sha256"] == reply["journal_sha256"] and
            clock_ns(cleanup["end_ns"], begin) - begin <= LIMITS["cleanup_ms"] * 1000000, "EXPORT_CLEANUP")
    for role in ACTORS:
        identity = state.current["entries"][role]["reference"]["id"]
        require(identity not in actors, "EXPORT_REUSED_ACTOR")
        actors.add(identity)


def verify(directory, commit, expected):
    digest(expected)
    require(re.fullmatch(r"[0-9a-f]{40}", commit) and commit != "0" * 40, "EXPORT_COMMIT")
    files = {}

    def load(name, limit=MAX_ARTIFACT):
        raw = read_file(directory, name, limit)
        files[name] = sha(raw)
        return raw

    intent = decode(load("intent.json"))
    start = clock_ns(intent["started_ns"])
    header = {**OFFLINE, "version": 1, "kind": "c0_offline_rehearsal", "source_files": source_files(ROOT),
        "commit": commit, "fixture_architecture": "aarch64", "started_ns": start,
        "registry_sha256": sha(canonical(list(TRIALS)))}
    require(canonical(header) == canonical(intent), "EXPORT_INTENT")
    summary = decode(load("summary.json"))
    duration = clock_ns(summary["completed_ns"], start) - start
    require(duration < LIMITS["suite_ms"] * 1000000, "EXPORT_DURATION")
    rows = summary["cases"]
    require(type(rows) is list and len(rows) == len(TRIALS) == 276, "EXPORT_COUNT")
    previous = files["intent.json"]
    actors, invocations, counts = set(), set(), Counter()
    elapsed = 0
    controls = NegativeControls()
    for number, (case, row) in enumerate(zip(TRIALS, rows)):
        token = row["invocation_id"]
        require(type(token) is str and re.fullmatch(r"[a-f0-9]{32}", token) and token not in invocations, "EXPORT_INVOCATION")
        invocations.add(token)
        status = {"positive": "REHEARSED", "invalid_experiment": "INVALID",
            "validator_only": "REJECTED_AS_EXPECTED"}[plan(case)["kind"]]
        spent = integer(row["elapsed_ns"], 0, CASE_NS)
        elapsed += spent
        counts[status] += 1
        meta = {"sequence": number, "previous": previous, "invocation_id": token,
            "case_id": case, "status": status, "elapsed_ns": spent}
        name = case + ".json"
        record = decode(load(name, LIMITS["output_bytes"]))
        previous = files[name]
        result = record["result"]
        require(canonical(row) == canonical(meta | {"sha256": previous}) and
            canonical(record) == canonical(OFFLINE | meta | {"result": result}), "EXPORT_CHAIN")
        if case.startswith("N."):
            control = controls.run(case) | {"case_id": case, "status": status}
            require(canonical(result) == canonical(control), "EXPORT_CONTROL")
        else:
            replay(case, token, result, load(token + ".watchdog.jsonl", JOURNAL_BYTES), actors)
    require(elapsed <= duration and len(actors) == 792 and not controls.controls, "EXPORT_COVERAGE")
    require(canonical(summary) == canonical(header | {"status": "REHEARSED", "completed_ns": start + duration,
        "counts": dict(counts), "cases": rows}), "EXPORT_SUMMARY")
    remaining = set(files)
    with os.scandir(directory) as entries:
        for entry in entries:
            require(entry.name in remaining, "EXPORT_INVENTORY")
            remaining.remove(entry.name)
    require(not remaining and len(files) == 542, "EXPORT_INVENTORY")
    require(manifest_digest(files) == expected and source_files(ROOT) == header["source_files"], "EXPORT_DIGEST")
    return {**OFFLINE, "kind": "c0_offline_readback", "commit": commit, "manifest_sha256": expected,
        "counts": dict(counts), "files": len(files), "simulated_actors": len(actors), "status": "VERIFIED_COPY"}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--results", type=Path, required=True)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--manifest-sha256", required=True)
    args = parser.parse_args()
    try:
        directory = os.open(args.results, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            report = verify(directory, args.commit, args.manifest_sha256)
        finally:
            os.close(directory)
    except (ValueError, OSError, KeyError, TypeError, IndexError, AttributeError, OverflowError):
        print("Offline C0 export verification failed.", file=sys.stderr)
        return 1
    sys.stdout.buffer.write(canonical(report))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
