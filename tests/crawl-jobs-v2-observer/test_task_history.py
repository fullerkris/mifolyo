"""Private task-source controls. No real processes are observed."""
import unittest
from unittest.mock import patch

import contracts as c
import task_history
import test_trial_runner as fixtures
from docker_backend import trial_admission
from test_oracle_bridge import OraclePair
from test_owned_resources import prepared
from test_runtime_admission import context, preparation
from test_trial_admission import trial_frames


def edit(raw, **changes):
    return c.canonical(c.decode(raw) | changes)


def feed(case="P3.heartbeat.1", role="target", arch="aarch64"):
    registry, _, _, _ = prepared(arch, case=case)
    snapshot = registry.snapshot()
    frames = trial_frames(snapshot)
    peer = trial_admission(snapshot, preparation(arch), context(arch), frames)[role]
    return peer, fixtures.task_feed(peer, c.decode(frames[role][0]))


class TaskHistoryTests(unittest.TestCase):
    def setUp(self):
        self.peer, self.data = feed()

    def reject(self, **changes):
        with self.assertRaises(c.Invalid) as caught:
            task_history.history(self.peer, **(self.data | changes))
        self.assertNotIn("PRIVATE-CANARY", str(caught.exception))

    def test_source_cursors_are_checked_before_local_numbering(self):
        for arch in ("aarch64", "x86_64"):
            for case in ("P1.pre.1.1", "P3.heartbeat.1"):
                for role in ("target", "observer", "oracle"):
                    peer, data = feed(case, role, arch)
                    expected = 4 if role == "target" and "heartbeat" in case else 2
                    row = task_history.history(peer, **data)
                    self.assertEqual(set(row), {"from_ns", "until_ns", "task_events", "lost_events"})
                    self.assertEqual(row["lost_events"], 0)
                    self.assertEqual([e["seq"] for e in row["task_events"]], list(range(expected)))
                    self.assertEqual([c.decode(e)["seq"] for e in data["events"]], list(range(41, 41 + expected)))
                    self.assertNotIn(b"window", c.canonical(row))

    def test_missing_prefix_middle_suffix_reorder_and_replay(self):
        events = self.data["events"]
        for i in range(4):
            self.reject(events=events[:i] + events[i + 1:])
            self.reject(events=events[:i] + [events[i - 1]] + events[i + 1:])
        self.reject(events=events[::-1])
        self.reject(events=events + events[:1])
        self.reject(events=[edit(row, seq=i) for i, row in enumerate(events)])
        self.reject(events=[events[0], *[edit(e, seq=44 + i) for i, e in enumerate(events[1:])]])

    def test_dropped_short_lifetime_cannot_hide_behind_a_valid_looking_history(self):
        # A producer advanced twice for a create/exit pair missed by the reader.
        # The surviving four events have contiguous numbers after renumbering.
        seal = self.data["drained"]
        self.reject(drained=edit(seal, next_seq=47))
        self.reject(drained=edit(seal, dropped=2))
        for key, value in (("drained", False), ("drained", 1), ("next_seq", 40), ("next_seq", True),
                ("next_seq", 2**53), ("dropped", False), ("dropped", -1), ("at_ns", 6000000)):
            self.reject(drained=edit(seal, **{key: value}))

    def test_other_generation_container_clock_or_source_cannot_supply_records(self):
        for key in ("invocation_sha256", "container_sha256", "context_sha256", "preparation_sha256"):
            with self.assertRaisesRegex(c.Invalid, "TASK_SCOPE"):
                task_history.history(self.peer | {key: c.sha(b"other")}, **self.data)
        with self.assertRaisesRegex(c.Invalid, "TASK_SCOPE"):
            task_history.history(self.peer | {"case_id": "P3.heartbeat.2"}, **self.data)
        self.reject(armed=edit(self.data["armed"], epoch=c.sha(b"new source")))
        _, other = feed(role="observer")
        for key in ("armed", "drained", "events", "confirmations"):
            self.reject(**{key: other[key]})
        for key in ("events", "confirmations"):
            rows = self.data[key]
            self.reject(**{key: [edit(rows[0], window=c.sha(b"reader")), *rows[1:]]})

    def test_barrier_rechecks_producer_generation_even_if_counters_match(self):
        seal = edit(self.data["drained"], epoch=c.sha(b"restarted"))
        with self.assertRaisesRegex(c.Invalid, "TASK_SOURCE_RESET"):
            task_history.history(self.peer, **(self.data | {"drained": seal}))
        # An earlier loss outside this window is harmless. A reset is not.
        armed = edit(self.data["armed"], dropped=19)
        window = c.sha(armed)
        stream = {key: [edit(row, window=window) for row in self.data[key]] for key in ("events", "confirmations")}
        seal = edit(self.data["drained"], window=window, dropped=19)
        self.assertEqual(task_history.history(self.peer, armed=armed, drained=seal, **stream)["lost_events"], 0)
        self.reject(armed=armed, drained=edit(seal, dropped=0), **stream)

    def test_exit_observations_cannot_replace_source_events(self):
        main, worker = self.data["confirmations"]
        for rows in ([], [main], [worker, worker], [main, main], [worker, main, worker]):
            self.reject(confirmations=rows)
        for key, value in (("live_ns", 3249999), ("live_ns", 5750000), ("exited_ns", 5749999),
                ("exited_ns", 7500001), ("tid", 2), ("start_ticks", 127), ("pid", True)):
            self.reject(confirmations=[main, edit(worker, **{key: value})])
        self.reject(events=self.data["events"][:2])

    def test_child_replacement_reader_and_invalid_exit_order(self):
        first, born, gone, last = self.data["events"]
        for change in (dict(kind="child"), dict(tid=1), dict(pid=2), dict(start_ticks=123),
                dict(at_ns=999999), dict(at_ns=5750001), dict(seq=True), dict(tid=4194305)):
            self.reject(events=[first, edit(born, **change), gone, last])
        self.reject(events=[first, born, edit(gone, start_ticks=127), last])
        self.reject(events=[edit(first, at_ns=1000000), born, gone, last])
        self.reject(events=[first, born, edit(gone, tid=1, start_ticks=124), edit(last, tid=3, start_ticks=126)])
        self.reject(events=[first, edit(born, tid=2), edit(gone, tid=2), last])

    def test_private_records_have_closed_fields_and_fixed_bounds(self):
        first, *rest = self.data["events"]
        for raw in (first + b" ", first[:-1], first + b"x" * 1024,
                first.replace(b"{", b'{"seq":41,', 1), edit(first, secret="PRIVATE-CANARY")):
            self.reject(events=[raw, *rest])
        self.reject(events=iter(self.data["events"]))
        self.reject(confirmations=None)
        self.reject(armed=edit(self.data["armed"], next_seq=-1))
        self.reject(drained=edit(self.data["drained"], at_ns=2**64))

    def test_loss_after_successful_peers_invalidates_and_cleans_up(self):
        source = fixtures.task_feed

        def lost(peer, identity):
            data = source(peer, identity)
            if peer["role"] == "oracle":
                data["drained"] = edit(data["drained"], dropped=1)
            return data

        with OraclePair(fixed_cut=True) as pair:
            runner = fixtures.rehearsal(pair)
            with patch.object(fixtures, "task_feed", lost), self.assertRaisesRegex(c.Invalid, "TRIAL_INVALID"):
                runner.run()
            self.assertEqual(runner.failure["after"], "ACTUAL_END")
            self.assertEqual(runner.model.phase, "ABSENCE_VERIFIED")
            self.assertFalse(pair.fake.containers or pair.fake.volumes)
            for private in (b"task_events", b"next_seq", b"confirmations", b"epoch"):
                self.assertNotIn(private, c.canonical(runner.failure))
