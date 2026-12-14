"""Exercise the entire closed registry with benign Python peers and fake Docker.

There is deliberately no engine, actor, host or case selector. Fixture clock
values exercise arithmetic; only the outer supervisor measures elapsed time.
"""
import argparse
from collections import Counter
from functools import partial
import os
from pathlib import Path
import secrets
import stat
import sys
import time

from contracts import LIMITS, MAX_ARTIFACT, TRIALS, Invalid, canonical, clock_ns, decode, digest, integer, require, sha
from controller import Coordinator
from docker_backend import trial_admission
from image_build import source_files
from owned_resources import ACTORS
from streams import Deadline
from test_oracle_bridge import OraclePair
from test_oracle_worker import final, held
from test_runtime_admission import context
from test_trial_runner import NegativeControls, rehearsal, send_held
from test_watchdog import profiles
from trial_runner import failure_receipt, held_receipt, plan, resume_stamp
from watchdog import WatchdogProcess, read_journal


OFFLINE = {"evidence_kind": "simulated", "native_trials_run": 0, "runtime_evidence": False,
    "execution_authorized": False, "m4_accepted": False}
ROOT = Path(__file__).resolve().parent
CASE_NS = sum(LIMITS[k] for k in ("admission_ms", "observation_ms", "cleanup_ms")) * 1000000


def witnesses(case):
    """Construct the fixed synthetic inputs; the separate worker checks them."""
    selected = plan(case)
    ordinal = selected["ordinal"]
    cut = held(pre=3500000) | {"ordinal": ordinal, "post_ns": 3400000 if ordinal > 1 else 0}
    end = final(case, pre=5500000)
    if case.startswith(("P1.", "F.")):
        completed = ordinal if case.startswith("P1.post.") else ordinal - 1
        cut.update(completed=completed, last_value=42 if completed else 0,
            transcript=list(range(1, completed + 1)) + [0] * (1050 - completed))
    elif case.startswith("P2."):
        _, prototype, pc, _ = case.split(".")
        cut.update(prototype=1 if prototype == "a" else 2, bytecode_pc=int(pc))
        end.update(prototype=1, bytecode_pc=7, ordinal=6)
    elif case.startswith("P3.heartbeat."):
        end = final(pre=5500000)
    else:
        end.update(pre_ns=cut["pre_ns"], post_ns=5500000)
    if ordinal == end["ordinal"]:
        end["pre_ns"] = cut["pre_ns"]
    return cut, end


def _delegate(expected, action, scope):
    return action == "cleanup" and scope == expected


def _mirror(fake, scope, _files, _delegate):
    # The supervisor owns an independent copy of the synthetic inventory.
    require(fake.evidence_kind == "simulated" and fake.scope == scope, "SUITE_BACKEND")
    return fake


def _denied(operation, reason):
    try:
        operation()
    except Invalid as error:
        require(str(error) == reason, "UNEXPECTED_REFUSAL")
        return
    raise Invalid("LOSS_NOT_DETECTED")


def _owner_eof(watch):
    watch.abandon()
    require(watch._process.exitcode == 0, "WATCHDOG_EXIT")
    saved = read_journal(watch.journal_path, watch.journal_identity_sha256)
    reply = saved["rows"][-1]["payload"] | {"journal_sha256": saved["sha256"],
        "journal_identity_sha256": saved["identity_sha256"]}
    watch._validate_result(reply)
    return reply


def _loss(pair, watch, case, cut, admission):
    """Only owned Python pipes are lost. Never turn a refusal into precision credit."""
    selected = plan(case)
    fault = selected["fault"]
    target, observer = pair.pair()
    session = pair.open_oracle()
    snapshot = pair.registry.snapshot()
    peers = trial_admission(snapshot, pair.preparation, context(),
        {role: stream.admission_frames for role, stream in pair.streams.items()})
    session.require_ready()
    admission.check()
    observation = Deadline(LIMITS["observation_ms"] / 1000)
    for stream in pair.streams.values():
        stream.deadline.end = min(stream.deadline.end, observation.end)
    phase = "TARGET_READY"
    if fault != "before-seize-loss":
        observer.arm_observer()
        observer.receive("ARMED")
        phase = "OBSERVER_ARMED"
        if fault != "seized-loss":
            target.start_target()
            phase = "TARGET_STARTED"
            if fault not in ("target-exit", "backpressure"):
                send_held(pair, cut)
                held_receipt(peers, pair.preparation, observer.receive("HELD"))
                phase = "HELD"
                if fault == "hold-deadline":
                    match = session.observe_held(observer)["payload"]
                    phase = "ORACLE_MATCHED"
    require(phase == selected["after"], "LOSS_PHASE")
    observation.check()
    detected = time.monotonic_ns()
    reply = None
    if fault in ("before-seize-loss", "seized-loss", "held-loss"):
        observer.close()
        _denied(lambda: observer.require_quiet_live(observer.phase), "NATIVE_ADMISSION_TRANSPORT")
    elif fault == "controller-loss":
        reply = _owner_eof(watch)
    elif fault == "transport-eof":
        observer._process.stdin.close()
        while not observer.stdout_eof:
            observer._pump(min(observation.remaining(), 0.01))
        _denied(lambda: session.observe_held(observer), "NATIVE_ADMISSION_TRANSPORT")
    elif fault == "target-exit":
        target.close()
        _denied(lambda: target.require_quiet_live("START_DISPATCHED"), "NATIVE_ADMISSION_TRANSPORT")
    elif fault == "backpressure":
        pair.fault("observer", "backpressure")
        require((pair.folders["observer"] / "blocked").exists(), "BACKPRESSURE")
        _denied(lambda: observer.receive("HELD"), "EARLY_EOF")
    else:
        require(fault == "hold-deadline", "LOSS_CASE")
        def expired():
            return resume_stamp(context(), 3000000, match["lower_ns"], match["upper_ns"],
                match["lower_ns"] + LIMITS["hold_ns"])
        _denied(lambda: observer.resume_observer(dispatch_check=expired), "TRIAL_DEADLINE")
    for stream in pair.streams.values():
        stream.close()
    received = pair.folders["observer"] / "received"
    require((received.read_bytes() if received.exists() else b"") ==
        (b"" if fault == "before-seize-loss" else b"A"), "UNEXPECTED_RESUME")
    if reply is None:
        reply = watch.close()
    evidence = {"invocation_sha256": pair.backend.scope_sha256, "fault": fault, "after": phase,
        "detected_ns": detected, "absent_ns": time.monotonic_ns(), "evidence_sha256": reply["journal_sha256"]}
    return failure_receipt(snapshot, evidence, reply) | {"loss": evidence}


def _pipes(case, invocation, directory, admission):
    cut, end = witnesses(case)
    size = 1024 if case.startswith("P3.received.") else 1023 if case.startswith("P3.receipt-race.") else 0
    with OraclePair(case=case, invocation=invocation, fixed_cut=True, cut_bytes=size) as pair:
        scope = pair.backend.scope_sha256
        watch = WatchdogProcess(pair.registry.scope, profiles(), directory,
            cleanup_authorizer=partial(_delegate, scope), backend_factory=partial(_mirror, pair.fake))
        try:
            for snapshot in pair.history:
                watch.publish(snapshot)
            admission.check()
            if case.startswith("F."):
                result = _loss(pair, watch, case, cut, admission)
                expected = result["loss"]["evidence_sha256"]
            else:
                driver = rehearsal(pair, supervisor=watch, at_cut=cut, at_end=end)
                admission.check()
                try:
                    result = driver.run()
                except Invalid:
                    if driver.failure is not None:
                        retain(directory / "failed-invocation.json", {**OFFLINE, **driver.failure,
                            "invocation_id": invocation, "invocation_sha256": scope})
                    raise
                expected = result["cleanup"]["journal_sha256"]
                replay = Coordinator(case, scope)
                for event in result["receipts"]:
                    replay.advance(event)
                require(not replay.failed and replay.phase == "ABSENCE_VERIFIED", "SUITE_CHAIN")
            require(result["case_id"] == case and result["runtime_evidence"] is False and
                result["execution_authorized"] is False and result["native_trials_run"] == 0, "SUITE_SCOPE")
            require(all(pair.streams[role].closed and pair.streams[role]._process.returncode is not None
                for role in ACTORS), "SUITE_LOCAL_CLEANUP")
            # Pin the original acknowledgement, never a fresh hash of whatever
            # happens to occupy the pathname after the supervisor has exited.
            result = result | {"invocation_sha256": scope, "journal_sha256": expected,
                "journal_identity_sha256": watch.journal_identity_sha256}
            check_journal(watch.journal_path, result)
            return result
        finally:
            if not watch.closed:
                watch.abandon()


def check_journal(path, result):
    saved = read_journal(path, result["journal_identity_sha256"])
    require(saved["sha256"] == result["journal_sha256"], "SUITE_JOURNAL_CHANGED")


def read_record(path):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        info = os.fstat(fd)
        require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and info.st_uid == os.getuid() and
            stat.S_IMODE(info.st_mode) == 0o600 and 0 < info.st_size <= MAX_ARTIFACT, "SUITE_RECORD")
        raw = os.pread(fd, MAX_ARTIFACT + 1, 0)
        require(len(raw) == info.st_size and os.path.samestat(info, path.lstat()), "SUITE_RECORD_CHANGED")
        return raw
    finally:
        os.close(fd)


def retain(path, value):
    raw = canonical(value)
    require(len(raw) <= MAX_ARTIFACT, "SUITE_RECORD_BOUND")
    with os.fdopen(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600), "wb") as output:
        output.write(raw)
        output.flush()
        os.fsync(output.fileno())
    require(read_record(path) == raw, "SUITE_RETENTION")
    return sha(raw)


class Suite:
    """One pass in registry order. A partial directory is never resumed or reused."""
    def __init__(self, directory):
        self.directory = directory
        self.started = self.last = time.monotonic_ns()
        self.end = self.started + LIMITS["suite_ms"] * 1000000
        self.used = False
        self.ids, self.rows = set(), []

    def _time(self):
        self.last = clock_ns(time.monotonic_ns(), self.last)
        require(self.last < self.end, "SUITE_DEADLINE")
        return self.last

    def run(self):
        require(not self.used and not sys.flags.optimize, "SUITE_STATE")
        self.used = True
        self.directory.mkdir(mode=0o700)
        sources = source_files(ROOT)
        commit = os.environ.get("GITHUB_SHA", "local")
        require(commit == "local" or (len(commit) == 40 and all(char in "0123456789abcdef" for char in commit)),
            "SUITE_COMMIT")
        header = {**OFFLINE, "version": 1, "kind": "c0_offline_rehearsal", "source_files": sources,
            "commit": commit, "fixture_architecture": "aarch64",
            "registry_sha256": sha(canonical(list(TRIALS))), "started_ns": self.started}
        previous = retain(self.directory / "intent.json", header)
        controls = None
        case = None
        try:
            for number, case in enumerate(TRIALS):
                begin = self._time()
                invocation = secrets.token_hex(16)
                require(invocation not in self.ids, "INVOCATION_REUSED")
                self.ids.add(invocation)
                kind = plan(case)["kind"]
                admission = Deadline(LIMITS["admission_ms"] / 1000)
                admission.end = min(admission.end, self.end / 1e9)
                require(self._time() + CASE_NS < self.end, "SUITE_REMAINING")
                if kind == "validator_only":
                    if controls is None:
                        controls = NegativeControls()
                    result = controls.run(case) | {"case_id": case, "status": "REJECTED_AS_EXPECTED"}
                    admission.check()
                else:
                    result = _pipes(case, invocation, self.directory, admission)
                    digest(result["invocation_sha256"])
                    digest(result["journal_sha256"])
                expected = {"positive": "REHEARSED", "invalid_experiment": "INVALID",
                    "validator_only": "REJECTED_AS_EXPECTED"}[kind]
                require(result["case_id"] == case and result["status"] == expected, "SUITE_OUTCOME")
                elapsed = self._time() - begin
                integer(elapsed, 0, CASE_NS)
                row = {"sequence": number, "previous": previous, "invocation_id": invocation,
                    "case_id": case, "status": expected, "elapsed_ns": elapsed}
                saved = retain(self.directory / f"{case}.json", {**OFFLINE, **row, "result": result})
                self.rows.append(row | {"sha256": saved})
                previous = saved
            require(controls and not controls.controls and len(self.rows) == len(self.ids) == len(TRIALS) == 276,
                "SUITE_INCOMPLETE")
            require(source_files(ROOT) == sources, "SUITE_SOURCE_CHANGED")
            require(read_record(self.directory / "intent.json") == canonical(header), "SUITE_INTENT_CHANGED")
            expected_files = {"intent.json"}
            for row in self.rows:
                record = self.directory / (row["case_id"] + ".json")
                expected_files.add(record.name)
                raw = read_record(record)
                require(sha(raw) == row["sha256"], "SUITE_CHANGED")
                if not row["case_id"].startswith("N."):
                    journal = self.directory / (row["invocation_id"] + ".watchdog.jsonl")
                    expected_files.add(journal.name)
                    check_journal(journal, decode(raw)["result"])
            require(set(os.listdir(self.directory)) == expected_files, "SUITE_INVENTORY")
            report = {**header, "status": "REHEARSED", "completed_ns": self._time(), "cases": self.rows,
                "counts": dict(Counter(row["status"] for row in self.rows))}
            retain(self.directory / "summary.json", report)
            return report
        except Exception:
            retain(self.directory / "invalid.json", {**OFFLINE, "status": "INVALID", "case_id": case,
                "completed_cases": len(self.rows), "previous": previous})
            raise Invalid("SUITE_INVALID") from None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, required=True, help="New private directory outside the source tree")
    args = parser.parse_args()
    os.umask(0o077)
    directory = args.output.resolve()
    require(not directory.is_relative_to(ROOT), "SUITE_OUTPUT")
    result = Suite(directory).run()
    print("Offline C0 rehearsal:", result["counts"], "native trials:", result["native_trials_run"])


if __name__ == "__main__":
    main()
