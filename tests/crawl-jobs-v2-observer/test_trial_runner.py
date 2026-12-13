"""Controller and evidence regressions with benign pipes and synthetic metadata."""
from collections import Counter
import copy
from types import SimpleNamespace
import unittest
from unittest.mock import patch

import contracts as c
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


def monitor(peers):
    return {role: c.canonical({key: peer[key] for key in ("role", "invocation_sha256", "container_sha256",
        "identity_sha256", "observation_sha256")} | {"from_ns": 1, "until_ns": 9000000000,
        "memory_peak": 4194304, "tasks_peak": 1, "restarts": 0, "oom_events": 0,
        "unexpected_tasks": 0, "policy_changes": 0, "identity_changes": 0, "lost_events": 0})
        for role, peer in peers.items()}


def cleaned(snapshot, backend, trigger="requested"):
    return {"kind": "cleanup", "reason": trigger, "journal_intact": True, "journal_sha256": c.sha(b"journal"),
        "journal_identity_sha256": c.sha(b"identity"), "result": cleanup(snapshot, backend, Deadline(1))}


class TrialTests(unittest.TestCase):
    def test_closed_negative_controls_use_only_inert_inputs_and_the_real_validators(self):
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
        message = {"events": 2, "ordinal": 1, "phase": "HELD", "read_bytes": 8, "version": 1}
        selected = held_receipt(peers, preparation(), native_message(c.canonical(message), "HELD"))
        binding = {key: selected[key] for key in ("case_id", "invocation_sha256", "artifacts_sha256", "role", "sequence", "previous")}
        def check(**changes):
            return c.receipt(c.canonical(selected | changes), **binding)
        def filtered():
            program = target_filter_program()
            # Offline interpretation, no syscall or live process selector.
            self.assertEqual(interpret(program, args=(7, 2, 0, 0, 0, 0)), 0x50001)
            self.assertEqual(interpret(program, args=(0x4205, 1, 1, 0, 0, 0)), 0x50001)
        controls = {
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
        for case in (item for item in c.TRIALS if item.startswith("N.")):
            for reject in controls.pop(plan(case)["control"]):
                with self.subTest(case=case):
                    if reject is filtered:
                        filtered()
                    else:
                        with self.assertRaises(c.Invalid):
                            reject()
        self.assertFalse(controls)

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

    def test_lifetime_data_must_cover_each_admitted_role_without_gaps_or_overages(self):
        registry, _, _, _ = prepared()
        snapshot = registry.snapshot()
        frames = trial_frames(snapshot)
        joined = trial_admission(snapshot, preparation(), context(), frames)
        valid = monitor(joined)
        self.assertEqual(confinement(valid, joined, frames, 20, 500)["oracle"], 4194304)
        for role in ACTORS:
            for key, value in (("identity_sha256", c.sha(b"borrowed")), ("until_ns", 499), ("from_ns", 21),
                    ("memory_peak", 1), ("memory_peak", c.LIMITS[role + "_memory"] + 1), ("tasks_peak", 2),
                    ("restarts", 1), ("oom_events", 1), ("unexpected_tasks", 1), ("identity_changes", 1),
                    ("policy_changes", 1), ("lost_events", True), ("canary", "not allowed")):
                raw = valid | {role: c.canonical(c.decode(valid[role]) | {key: value})}
                with self.subTest(role=role, key=key), self.assertRaises(c.Invalid):
                    confinement(raw, joined, frames, 20, 500)

    def test_every_lifecycle_loss_is_invalid_and_needs_its_own_cleanup(self):
        for case in (case for case in c.TRIALS if case.startswith("F.")):
            scope = fixture_scope(case)
            registry, backend = Registry(scope, lambda _: None), FakeDocker(scope)
            prepare_resources(registry, backend, Deadline(1))
            snapshot = registry.snapshot()
            fault = {"invocation_sha256": c.sha(c.canonical(scope)), "fault": case.split(".")[1],
                "after": plan(case)["after"], "detected_ns": 100, "absent_ns": 200, "evidence_sha256": c.sha(b"fixture")}
            reply = cleaned(snapshot, backend, "owner_eof" if fault["fault"] == "controller-loss" else "requested")
            result = failure_receipt(snapshot, fault, reply)
            self.assertEqual(result["status"], "INVALID")
            self.assertFalse(result["runtime_evidence"])
            for change in ({"after": "FINISHED"}, {"absent_ns": 5000000101}, {"invocation_sha256": c.sha(b"other")}):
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
        with OraclePair() as pair:
            # Use a deterministic Linux epoch in both fixtures. Wall-clock
            # process startup/scheduling is deliberately not a timing sample.
            from test_oracle_bridge import ORACLE
            script = ORACLE.replace('2000000 + time.monotonic_ns() - config["clock_origin"]', '4000000')
            with patch("test_oracle_bridge.ORACLE", script):
                target, observer = pair.pair()
                session = pair.open_oracle()
            _, _, history, _ = prepared()
            supervisor = WatchdogProcess(pair.registry.scope, profiles(), pair.root,
                cleanup_authorizer=delegate_cleanup, backend_factory=absent_backend)
            try:
                for row in history:
                    supervisor.publish(row)
                original_start, original_resume, original_close = target.start_target, observer.resume_observer, session.close
                def start():
                    original_start()
                    pair.set_state(held(pre=3500000))
                    pair.fault("observer", "held")
                def resume():
                    original_resume()
                    pair.set_state(final(pre=5500000))
                    (pair.folders["target"] / "finish").write_text("yes")
                def close():
                    original_close()
                    for role in ACTORS:
                        pair.stopped(role)
                # Benign observer exits after the final frame.
                def transport():
                    observer._process.stdin.close()
                    return finish()
                finish = observer.finish_transport
                target.start_target, observer.resume_observer = start, resume
                observer.finish_transport, session.close = transport, close
                peers = trial_admission(pair.registry.snapshot(), pair.preparation, context(),
                    {role: stream.admission_frames for role, stream in pair.streams.items()})
                times = iter([3000000, 5000000, 6000000, 7000000, 8000000, 9000000, 10000000])
                runner = Rehearsal(pair.backend, supervisor, pair.preparation, context(), lambda: next(times), lambda: monitor(peers))
                result = runner.run()
                self.assertFalse(result["runtime_evidence"] or result["execution_authorized"])
                self.assertEqual(result["metrics"]["bounds"]["hold_upper_ns"], 2000003)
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
