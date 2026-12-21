"""Controller and evidence regressions with benign pipes and synthetic metadata."""
from collections import Counter
import copy
import os
from types import SimpleNamespace
import unittest
from unittest.mock import patch

import contracts as c
import task_history
from controller import Coordinator, native_message
from docker_backend import prepare_resources, trial_admission
from owned_resources import ACTORS, Registry, cleanup
from streams import Deadline
from test_oracle_bridge import OraclePair
from test_oracle_worker import held, final
from test_owned_resources import FakeDocker, fixture_scope, prepared
from test_runtime_admission import changed, context, preparation
from test_trial_admission import trial_frames
from trial_runner import Rehearsal, cleanup_receipt, confinement, failure_receipt, held_receipt, plan, timing
from watchdog import WatchdogProcess
from test_watchdog import absent_backend, delegate_cleanup, profiles


def task_feed(peer, identity):
    """Synthetic source snapshots and separate exit checks. No host observation."""
    role = peer["role"]
    heartbeat = role == "target" and peer["case_id"].startswith("P3.heartbeat.")
    main = {key: identity[key] for key in ("pid", "tid", "start_ticks")}
    epoch = c.sha(b"fixture-" + role.encode())
    armed = c.canonical(dict(scope=task_history.scope(peer), epoch=epoch,
        at_ns=1000000, next_seq=41, dropped=0))
    window = c.sha(armed)
    drained = c.canonical(dict(window=window, epoch=epoch, at_ns=7500000, next_seq=45 if heartbeat else 43,
        dropped=0, drained=True))
    events = [dict(main, seq=41, kind="main", at_ns=1500000)]
    checks = [dict(main, live_ns=2100000, exited_ns=7000000)]
    if heartbeat:
        worker = dict(pid=1, tid=3, start_ticks=126)
        events.extend([dict(worker, seq=42, kind="thread", at_ns=3250000),
            dict(worker, seq=43, kind="exit", at_ns=5750000)])
        checks.append(dict(worker, live_ns=3400000, exited_ns=6000000))
    exit_ns = {"observer": 5250000, "target": 6250000, "oracle": 6500000}[role]
    events.append(dict(main, seq=44 if heartbeat else 42, kind="exit", at_ns=exit_ns))
    return dict(armed=armed, drained=drained, events=[c.canonical(dict(row, window=window)) for row in events],
        confirmations=[c.canonical(dict(row, window=window)) for row in checks])


def monitor(peers, frames):
    result = {}
    for role, peer in peers.items():
        feed = task_feed(peer, c.decode(frames[role][0]))
        history = task_history.history(peer, **feed)
        result[role] = c.canonical({key: peer[key] for key in ("role", "invocation_sha256", "container_sha256",
            "identity_sha256", "observation_sha256")} | history | {"memory_peak": 4194304,
            "tasks_peak": len(history["task_events"]) // 2, "restarts": 0, "oom_events": 0,
            "unexpected_tasks": 0, "policy_changes": 0, "identity_changes": 0})
    return result


def cleaned(snapshot, backend, trigger="requested"):
    return {"kind": "cleanup", "reason": trigger, "journal_intact": True, "journal_sha256": c.sha(b"journal"),
        "journal_identity_sha256": c.sha(b"identity"), "result": cleanup(snapshot, backend, Deadline(1))}


def held_message(ordinal):
    return {"events": ordinal * 2, "ordinal": ordinal, "phase": "HELD",
        "read_bytes": 8 * (5 * ordinal + 2), "version": 1}


def send_held(pair, sample):
    pair.set_state(sample)
    (pair.folders["observer"] / "held.json").write_bytes(c.canonical(held_message(sample["ordinal"])))
    pair.fault("observer", "held")


# Only these deterministic controller times are used by the full offline suite.
FIXTURE_TICKS = (3000000, 3750000, 5000000, 6000000, 7000000, 8000000, 9000000, 10000000)


def rehearsal(pair, *, supervisor=None, at_cut=None, at_end=None, times=None):
    """Only the peers are stand-ins; all controller sends and receives use pipes."""
    target, observer = pair.pair()
    session = pair.open_oracle()
    snapshot = pair.registry.snapshot()
    if supervisor is None:
        supervisor = SimpleNamespace(state=SimpleNamespace(current=snapshot), closed=False,
            close=lambda: cleaned(snapshot, pair.fake))
    original_start, original_resume, original_close = target.start_target, observer.resume_observer, session.close
    def start():
        original_start()
        send_held(pair, at_cut or held(pre=3500000))
    def resume(**kwargs):
        when = original_resume(**kwargs)
        pair.set_state(at_end or final(pre=5500000))
        (pair.folders["target"] / "finish").write_text("yes")
        return when
    def close():
        original_close()
        for role in ACTORS:
            pair.stopped(role)
    def transport():
        observer._process.stdin.close()
        return finish()
    finish = observer.finish_transport
    target.start_target, observer.resume_observer = start, resume
    observer.finish_transport, session.close = transport, close
    frames = {role: stream.admission_frames for role, stream in pair.streams.items()}
    peers = trial_admission(snapshot, pair.preparation, context(pair.architecture), frames)
    # Deterministic fixture times only; host scheduling is not a calibration sample.
    ticks = iter(times or FIXTURE_TICKS)
    return Rehearsal(pair.backend, supervisor, pair.preparation, context(pair.architecture),
        lambda: next(ticks), lambda: monitor(peers, frames))


class NegativeControls:
    """Fixed, inert validator inputs shared by the suite and unit regressions."""
    def __init__(self):
        from build_tools import target_manifest
        from profiles import target_filter_program
        from test_architecture_review import inert_elf
        from test_filter import interpret

        registry, _, _, _ = prepared()
        snapshot = registry.snapshot()
        raw = trial_frames(snapshot)
        def join(index, **fields):
            return trial_admission(snapshot, preparation(), context(),
                raw | {"target": changed(raw["target"], index, **fields)})
        peers = join(0)
        target = peers["target"]
        identity = c.decode(raw["target"][0])
        process = {"container_sha256": target["container_sha256"], "executable_sha256": identity["executable_sha256"],
            "kernel_boot_sha256": identity["boot_sha256"], "pid_namespace": identity["pid_ns"],
            "user_namespace": identity["user_ns"], "time_namespace": identity["time_ns"],
            "uid_map_sha256": identity["uid_map_sha256"], "gid_map_sha256": identity["gid_map_sha256"],
            "start_ticks": identity["start_ticks"], "pid": 1, "tid": 1, "uid": 999, "gid": 999,
            "capabilities": dict.fromkeys(c.CAPS, 0)}
        c.identity(process)
        elf, _ = inert_elf()
        target_manifest(elf)
        message = {"events": 2, "ordinal": 1, "phase": "HELD", "read_bytes": 40, "version": 1}
        selected = held_receipt(peers, preparation(), native_message(c.canonical(message), "HELD"))
        binding = {key: selected[key] for key in ("case_id", "invocation_sha256", "artifacts_sha256", "role", "sequence", "previous")}
        def check(**changes):
            return c.receipt(c.canonical(selected | changes), **binding)
        def filtered():
            program = target_filter_program()
            # Offline interpretation, no syscall or live process selector.
            c.require(interpret(program, args=(7, 2, 0, 0, 0, 0)) == 0x50001 and
                interpret(program, args=(0x4205, 1, 1, 0, 0, 0)) == 0x50001, "FILTER_CONTROL")
        self.message, self.peers = message, peers
        self.controls = {
            "executable": [lambda: join(0, executable_sha256=c.sha(b"other"))],
            "process_generation": [lambda: c.same_identity(process, process | {"start_ticks": 1})],
            "namespace": [lambda: join(0, pid_ns=context()["host_pid_ns"]), lambda: join(0, user_ns=1)],
            "instruction": [lambda: target_manifest(elf[:0x110] + bytes(4) + elf[0x114:])],
            "invocation": [lambda: check(case_id="P1.post.1.1"), lambda: check(invocation_sha256=c.sha(b"other"))],
            "boundary": [lambda: plan("P1.unknown.1.1"), lambda: held_receipt(peers, preparation(), message | {"ordinal": 2})],
            "receipt_order": [lambda: check(sequence=1), lambda: check(previous=c.sha(b"duplicate"))],
            "stop_reason": [lambda: check(payload=selected["payload"] | {"stop": "SIGTRAP"})],
            "capability": [lambda: join(1, caps=[1, 0, 0, 0, 0]), lambda: join(1, caps=[0] * 4)],
            "confinement": [lambda: join(1, seccomp=0), lambda: join(1, seccomp_filters=2)],
            "request_scope": [filtered],
            "wire_disclosure": [lambda: check(canary="PRIVATE"), lambda: c.receipt(c.canonical(selected)[:-1], **binding),
                lambda: c.receipt(b"x" * 1025, **binding)],
        }
    def run(self, case):
        selected = plan(case)
        c.require(selected["kind"] == "validator_only" and selected["control"] in self.controls, "CONTROL_CASE")
        checks = self.controls.pop(selected["control"])
        c.require(checks, "EMPTY_CONTROL")
        for check in checks:
            if selected["control"] == "request_scope":
                check()
                continue
            try:
                check()
            except c.Invalid:
                continue
            raise c.Invalid("CONTROL_ACCEPTED")
        return {"control": selected["control"], "checks": len(checks)}


class TrialTests(unittest.TestCase):
    def test_closed_negative_controls_use_only_inert_inputs_and_the_real_validators(self):
        controls = NegativeControls()
        for case in (item for item in c.TRIALS if item.startswith("N.")):
            with self.subTest(case=case):
                self.assertGreater(controls.run(case)["checks"], 0)
        self.assertFalse(controls.controls)
        for update in ({"events": 1}, {"events": 3}, {"read_bytes": 32}, {"read_bytes": 41}, {"extra": "private"}):
            with self.subTest(update=update), self.assertRaises(c.Invalid):
                held_receipt(controls.peers, preparation(), controls.message | update)

    def test_registry_has_no_generic_native_fallback(self):
        kinds = Counter(plan(case)["kind"] for case in c.TRIALS)
        self.assertEqual(kinds, {"positive": 240, "invalid_experiment": 24, "validator_only": 12})
        self.assertEqual(len({plan(case)["control"] for case in c.TRIALS if case.startswith("N.")}), 12)
        self.assertEqual(plan("P2.b.7.9")["ordinal"], 5)
        self.assertEqual(plan("P2.a.7.9")["ordinal"], 6)
        for case in ("N.00", "P3.heartbeat.11", "P1.pre.3.1", "F.kill.1", None, [], 123):
            with self.assertRaises(c.Invalid):
                plan(case)

    def test_late_target_continuation_and_earlier_pauses_both_count(self):
        ctx = context()
        begin = 2**53 + 2000000
        ctx.update(not_before_ns=begin, not_after_ns=begin + 500000000)
        lower = begin + 230000000
        cut = {"lower_ns": lower, "upper_ns": lower + 40}
        post = lower + c.LIMITS["hold_ns"] - 2
        result = timing(ctx, begin, cut, lower + 45, {"post_ns": post}, post)
        self.assertEqual(result["hold_upper_ns"], 20000000)
        self.assertEqual(result["aggregate_pause_upper_ns"], 250000000)
        for dispatch, actual_end, finished in ((lower + 39, post, post), (lower + 45, post + 1, post + 1),
                (lower + 45, post, post + 1), (lower + 45, post, post - 1), (lower + 45, None, post)):
            with self.assertRaises(c.Invalid):
                timing(ctx, begin, cut, dispatch, {"post_ns": actual_end}, finished)

    def lifetime(self, case="P1.pre.1.1", architecture="aarch64"):
        registry, _, _, _ = prepared(architecture, case=case)
        snapshot = registry.snapshot()
        frames = trial_frames(snapshot)
        joined = trial_admission(snapshot, preparation(architecture), context(architecture), frames)
        bounds = timing(context(architecture), 3000000, {"lower_ns": 3500000, "upper_ns": 4000000},
            5000000, {"post_ns": 5500001}, 6000000)
        return monitor(joined, frames), (joined, frames, bounds, 7000000, 8000000)

    def test_lifetime_data_must_cover_each_admitted_role_without_gaps_or_overages(self):
        valid, args = self.lifetime()
        self.assertEqual(confinement(valid, *args)["oracle"], 4194304)
        for role in ACTORS:
            for key, value in (("identity_sha256", c.sha(b"borrowed")), ("until_ns", 6999999), ("until_ns", 8000001), ("from_ns", 2000002),
                    ("memory_peak", 1), ("memory_peak", c.LIMITS[role + "_memory"] + 1), ("tasks_peak", 2),
                    ("restarts", 1), ("oom_events", 1), ("unexpected_tasks", 1), ("identity_changes", 1),
                    ("policy_changes", 1), ("lost_events", True), ("canary", "not allowed")):
                raw = valid | {role: c.canonical(c.decode(valid[role]) | {key: value})}
                with self.subTest(role=role, key=key), self.assertRaises(c.Invalid):
                    confinement(raw, *args)

    def test_peak_and_endpoints_do_not_authorize_missing_or_serial_workers(self):
        for arch in ("aarch64", "x86_64"):
            valid, args = self.lifetime("P3.heartbeat.1", arch)
            self.assertEqual(confinement(valid, *args)["target"], 4194304)
            row = c.decode(valid["target"])
            first, born, gone, last = row["task_events"]
            serial = [first, dict(born, tid=4, at_ns=3050000), dict(gone, tid=4, at_ns=3100000), born, gone, last]
            for sequence in ([first, last], serial):
                events = [dict(event, seq=i) for i, event in enumerate(sequence)]
                raw = c.canonical(row | {"task_events": events})
                self.assertLessEqual(len(raw), c.LIMITS["receipt_bytes"])
                with self.assertRaisesRegex(c.Invalid, "TASK_COUNT"):
                    confinement(valid | {"target": raw}, *args)
            del row["task_events"]
            with self.assertRaises(c.Invalid):
                confinement(valid | {"target": c.canonical(row)}, *args)

    def test_task_stream_rejects_gaps_substitute_generations_and_impossible_intervals(self):
        valid, args = self.lifetime("P3.heartbeat.10")
        changes = ((0, {"at_ns": 999999}), (0, {"at_ns": 2000002}), (0, {"seq": False}),
            (1, {"seq": 2}), (1, {"kind": "child"}), (1, {"at_ns": 2999999}), (1, {"at_ns": 3500001}),
            (1, {"pid": True}), (1, {"tid": 4194305}), (1, {"start_ticks": 123}),
            (2, {"at_ns": 5500000}), (2, {"at_ns": 6000001}), (2, {"tid": 4}), (2, {"start_ticks": 127}),
            (3, {"seq": 4}), (3, {"kind": "thread"}), (3, {"at_ns": 5700000}), (3, {"at_ns": 7000001}),
            (3, {"start_ticks": 126}), (3, {"tid": 3}), (3, {"private": "CANARY"}))
        for index, change in changes:
            row = c.decode(valid["target"])
            row["task_events"][index].update(change)
            with self.subTest(index=index, change=change), self.assertRaises(c.Invalid) as caught:
                confinement(valid | {"target": c.canonical(row)}, *args)
            self.assertNotIn("CANARY", str(caught.exception))
        for replacement in ({"tid": 1}, {"tid": 2}, {"pid": 3}):
            row = c.decode(valid["target"])
            for worker in row["task_events"][1:3]:
                worker.update(replacement)
            with self.subTest(replacement=replacement), self.assertRaises(c.Invalid):
                confinement(valid | {"target": c.canonical(row)}, *args)

    def test_each_main_exit_is_bounded_by_its_own_last_operation(self):
        valid, args = self.lifetime()
        for role, minimum in (("observer", 5000000), ("target", 5500001), ("oracle", 6000000)):
            row = c.decode(valid[role])
            row["task_events"][-1]["at_ns"] = minimum - 1
            with self.subTest(role=role), self.assertRaisesRegex(c.Invalid, "TASK_INTERVAL"):
                confinement(valid | {role: c.canonical(row)}, *args)
            joined, frames, *rest = args
            other = frames | {role: changed(frames[role], 0, start_ticks=128)}
            with self.assertRaisesRegex(c.Invalid, "MONITOR_GENERATION"):
                confinement(valid, joined, other, *rest)

    def test_unexpected_worker_invalidates_a_clean_exit_and_cleanup_still_runs(self):
        with OraclePair(fixed_cut=True) as pair:
            runner = rehearsal(pair)
            raw = runner.monitor()
            row = c.decode(raw["oracle"])
            row["task_events"].insert(1, dict(row["task_events"][0], kind="thread", tid=2, at_ns=4000000, seq=1))
            runner.monitor = lambda: raw | {"oracle": c.canonical(row)}
            with self.assertRaisesRegex(c.Invalid, "TRIAL_INVALID"):
                runner.run()
            self.assertEqual(runner.failure["after"], "ACTUAL_END")
            self.assertEqual(runner.model.phase, "ABSENCE_VERIFIED")
            self.assertNotIn(b"task_events", c.canonical(runner.failure))
            self.assertFalse(pair.fake.containers or pair.fake.volumes)

    def test_every_lifecycle_loss_is_invalid_and_needs_its_own_cleanup(self):
        for case in (case for case in c.TRIALS if case.startswith("F.")):
            scope = fixture_scope(case)
            registry, backend = Registry(scope, lambda _: None), FakeDocker(scope)
            prepare_resources(registry, backend, Deadline(1))
            snapshot = registry.snapshot()
            reply = cleaned(snapshot, backend, "owner_eof" if case.startswith("F.controller-loss.") else "requested")
            fault = {"invocation_sha256": c.sha(c.canonical(scope)), "fault": case.split(".")[1],
                "after": plan(case)["after"], "detected_ns": 100, "absent_ns": 200, "evidence_sha256": reply["journal_sha256"]}
            result = failure_receipt(snapshot, fault, reply)
            self.assertEqual(result["status"], "INVALID")
            self.assertFalse(result["runtime_evidence"])
            for change in ({"after": "FINISHED"}, {"absent_ns": 5000000101}, {"invocation_sha256": c.sha(b"other")},
                    {"evidence_sha256": c.sha(b"other journal")}):
                with self.assertRaises(c.Invalid):
                    failure_receipt(snapshot, fault | change, reply)
            with self.assertRaises(c.Invalid):
                failure_receipt(snapshot, fault, reply | {"journal_intact": False})
            with self.assertRaises(c.Invalid):
                failure_receipt(snapshot, fault, reply | {"reason": "deadline"})

    def test_ambiguous_or_partial_creation_cannot_close_even_if_names_are_absent(self):
        registry, backend, history, _ = prepared()
        reply = cleaned(registry.snapshot(), backend)
        for missing in (history[0], history[-2]):
            with self.assertRaises(c.Invalid):
                cleanup_receipt(cleaned(missing, backend), missing)
        broken = copy.deepcopy(reply)
        broken["result"]["resources"][0].update(absent=False, result="cleanup_not_proven")
        broken["result"]["complete"] = False
        with self.assertRaises(c.Invalid):
            cleanup_receipt(broken, registry.snapshot())

    def test_closed_rehearsal_drives_real_pipes_and_independent_supervisor(self):
        with OraclePair(fixed_cut=True) as pair:
            supervisor = WatchdogProcess(pair.registry.scope, profiles(), pair.root,
                cleanup_authorizer=delegate_cleanup, backend_factory=absent_backend)
            try:
                for row in pair.history:
                    supervisor.publish(row)
                runner = rehearsal(pair, supervisor=supervisor)
                result = runner.run()
                self.assertFalse(result["runtime_evidence"] or result["execution_authorized"])
                self.assertEqual(result["metrics"]["bounds"]["hold_upper_ns"], 2000003)
                self.assertEqual(result["totals"]["frames"], 12 + 3 + 4 + 4 + 1 + 3 + 11)
                self.assertLessEqual(result["totals"]["bytes"], c.LIMITS["output_bytes"])
                replay = Coordinator(result["case_id"], pair.backend.scope_sha256)
                for event in result["receipts"]:
                    replay.advance(event)
                self.assertEqual(replay.phase, "ABSENCE_VERIFIED")
                self.assertFalse(replay.failed)
                with self.assertRaisesRegex(c.Invalid, "TRIAL_REPLAY"):
                    runner.run()
            finally:
                if not supervisor.closed:
                    supervisor.close()

    def test_post_effect_and_nested_vm_cuts_do_not_collapse_to_the_first_hit(self):
        last = final(pre=3500000) | {"finished": 0, "post_ns": 3400000}
        nested = held(pre=3500000) | {"prototype": 2, "bytecode_pc": 7, "ordinal": 5, "post_ns": 3400000}
        end = final("P2.b.7.9", pre=5500000) | {"prototype": 1, "bytecode_pc": 7, "ordinal": 6}
        for case, arch, cut, complete in (("P1.post.1050.10", "aarch64", last, final(pre=3500000) | {"post_ns": 5500000}),
                ("P2.b.7.9", "x86_64", nested, end)):
            with self.subTest(case=case), OraclePair(case=case, architecture=arch, fixed_cut=True) as pair:
                result = rehearsal(pair, at_cut=cut, at_end=complete).run()
                self.assertEqual(result["metrics"]["held_receipt"]["payload"]["ordinal"], cut["ordinal"])
                self.assertEqual(result["native_trials_run"], 0)

    def test_async_cuts_retain_their_classification_through_clean_eof(self):
        for family, before, expected in (("heartbeat", 0, "not_applicable"), ("pre-send", 0, "known_pre_acknowledgment"),
                ("received", 1024, "unknown"), ("receipt-race", 1023, "known_pre_acknowledgment")):
            case = "P3." + family + ".2"
            with self.subTest(case=case), OraclePair(case=case, fixed_cut=True, cut_bytes=before) as pair:
                end = final(pre=5500000) if family == "heartbeat" else final(case, pre=3500000) | {"post_ns": 5500000}
                result = rehearsal(pair, at_end=end).run()
                client = result["metrics"]["client"]
                self.assertEqual(client["classification_at_cut"], expected)
                self.assertEqual(client["complete_after_cut"], family in ("pre-send", "receipt-race"))
                self.assertEqual(client["eof"], family != "heartbeat")

    def test_no_resume_after_early_target_output_or_expiry_during_backpressure(self):
        for fault in ("early_target", "blocked"):
            with self.subTest(fault=fault), OraclePair(fixed_cut=True) as pair:
                runner = rehearsal(pair, times=[3000000, 3750000, 5000000, 23500000, 24000000, 25000000])
                observer = pair.streams["observer"]
                writes, original = [], os.write
                def write(fd, data):
                    if fd == observer._process.stdin.fileno() and data == b"R":
                        writes.append(data)
                        raise BlockingIOError
                    return original(fd, data)
                def authorize(action):
                    if fault == "early_target" and action == "actor_input" and runner.model.phase == "ORACLE_MATCHED":
                        pair.fault("target", "extra")
                        pair.auth_hook = None
                    return True
                pair.auth_hook = authorize
                with patch("streams.os.write", side_effect=write), self.assertRaisesRegex(c.Invalid, "TRIAL_INVALID"):
                    runner.run()
                self.assertEqual(writes, [b"R"] if fault == "blocked" else [])
                self.assertEqual((pair.folders["observer"] / "received").read_bytes(), b"A")
                self.assertEqual(runner.failure["after"], "ORACLE_MATCHED")
                self.assertTrue(runner.model.failed)
                self.assertEqual(runner.model.phase, "ABSENCE_VERIFIED")

    def test_failed_end_or_cleanup_never_becomes_a_positive_sample(self):
        for fault in ("late_end", "restart", "missing_monitor", "reversed_clock", "cleanup_timeout"):
            with self.subTest(fault=fault), OraclePair(fixed_cut=True) as pair:
                ticks = [3000000, 3750000, 5000000, 6000000, 7000000, 8000000, 9000000, 10000000]
                if fault == "reversed_clock":
                    ticks[-2] = 4000000
                if fault == "cleanup_timeout":
                    ticks[-1] += 5000000000
                runner = rehearsal(pair, times=ticks, at_end=final(pre=25000000) if fault == "late_end" else None)
                if fault == "restart":
                    stopped = pair.stopped
                    def restarted(role):
                        stopped(role)
                        if role == "observer":
                            pair.fake.containers[pair.streams[role].binding["container_id"]]["RestartCount"] = 1
                    pair.stopped = restarted
                if fault == "missing_monitor":
                    runner.monitor = lambda: {"private": b"never export"}
                with self.assertRaisesRegex(c.Invalid, "TRIAL_INVALID"):
                    runner.run()
                self.assertNotIn(b"never export", c.canonical(runner.failure))
                self.assertTrue(runner.model.failed)
                self.assertEqual(runner.failure["cleanup"] is None, fault in ("reversed_clock", "cleanup_timeout"))
                self.assertFalse(pair.fake.containers or pair.fake.volumes)

    def test_refused_dispatch_closes_every_transport_and_still_requests_cleanup(self):
        with OraclePair() as pair:
            pair.pair()
            pair.open_oracle()
            snapshot = pair.registry.snapshot()
            called = []
            def close():
                called.append(True)
                return cleaned(snapshot, pair.fake)
            watchdog = SimpleNamespace(state=SimpleNamespace(current=snapshot), closed=False, close=close)
            runner = Rehearsal(pair.backend, watchdog, pair.preparation, context(), lambda: 5000000, lambda: None)
            pair.auth_hook = lambda action: action != "trial_dispatch"
            with self.assertRaisesRegex(c.Invalid, "TRIAL_INVALID"):
                runner.run()
            self.assertTrue(runner.model.failed)
            self.assertEqual(called, [True])
            self.assertTrue(all(stream.closed for stream in pair.streams.values()))
            self.assertFalse((pair.folders["observer"] / "received").exists())

    def test_insufficient_shared_receipt_budget_refuses_before_arming(self):
        for key, limit in (("frames", c.LIMITS["receipts"]), ("bytes", c.LIMITS["output_bytes"])):
            with self.subTest(key=key), OraclePair(fixed_cut=True) as pair:
                runner = rehearsal(pair)
                setattr(pair.budget, key, limit)
                with self.assertRaisesRegex(c.Invalid, "TRIAL_INVALID"):
                    runner.run()
                self.assertFalse((pair.folders["observer"] / "received").exists())
                self.assertEqual([row["kind"] for row in runner.failure["receipts"]], ["INVALID", "ABSENCE_VERIFIED"])
                self.assertFalse(pair.fake.containers or pair.fake.volumes)
