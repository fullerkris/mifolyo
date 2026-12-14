"""Exercise the Desktop clock diagnostic with bounded pipes, never Docker."""
from contextlib import contextmanager
import os
import subprocess
import unittest
from unittest.mock import patch

import desktop_clock as clock
from contracts import Invalid, canonical, sha


IMAGE = "sha256:" + "a" * 64
SAMPLE = {"kernel_boot_sha256": sha(b"boot"), "ns_device": 4, "time_ns": 502,
    "time_offsets_sha256": sha(b"offsets"), "resolution_ns": 1}


class DesktopClockTests(unittest.TestCase):
    def topology(self, joined=None, other=None, *, unstable=False):
        events = []
        owner = "a" * 64

        @contextmanager
        def peer(image, label, deadline, *, topology, cidfile=None, join=None):
            self.assertTrue(topology)
            if cidfile:
                cidfile.write_bytes(owner.encode() + b"\n")
                name, sample = "first", {"pid_ns": 1}
            elif join:
                self.assertEqual(join, owner)
                name, sample = "joined", {"pid_ns": 1, **(joined or {})}
            else:
                name, sample = "other", {"pid_ns": 2, **(other or {})}
            events.append(name)
            yield SAMPLE | sample
            events.append("release " + name)
            if unstable and name == "first":
                raise Invalid("CLOCK_CHANGED")

        with patch.object(clock, "peer", peer), patch.object(subprocess, "check_output", return_value=b""):
            result = clock.compare(IMAGE, topology=True)
        self.assertNotIn(b"pid_ns", canonical(result))
        self.assertNotIn(SAMPLE["kernel_boot_sha256"].encode(), canonical(result))
        self.assertEqual(result["native_trials_run"], 0)
        self.assertFalse(result["host_admitted"] or result["execution_authorized"] or result["runtime_evidence"])
        return result, events

    def test_pid_sharing_does_not_establish_a_common_clock(self):
        report, events = self.topology({"time_ns": 503})
        self.assertEqual(events, ["first", "joined", "other", "release other", "release joined", "release first"])
        self.assertTrue(report["pid_layout_verified"])
        self.assertEqual(report["status"], "MISMATCH")
        self.assertEqual(report["pair_differences"], {"private1_joined": ["time_ns"],
            "private1_private2": [], "joined_private2": ["time_ns"]})
        self.assertEqual(report["differing_fields"], ["time_ns"])
        self.assertEqual(self.topology()[0]["status"], "MATCH")

    def test_topology_requires_a_stable_pid_layout_in_one_kernel_domain(self):
        for case in ({"joined": {"pid_ns": 3}}, {"other": {"pid_ns": 1}},
                {"other": {"ns_device": 9}}, {"joined": {"kernel_boot_sha256": sha(b"other")}},
                {"unstable": True}):
            with self.subTest(case=case):
                result, _ = self.topology(**case)
                self.assertEqual(result["status"], "UNAVAILABLE")
                self.assertFalse(result["pid_layout_verified"])
                self.assertIsNone(result["pair_differences"])
                self.assertIsNone(result["differing_fields"])

    def test_never_join_a_missing_ambiguous_or_unowned_peer(self):
        first = "a" * 64
        label = "org.mifolyo.clock-check=generated"
        with patch.object(subprocess, "Popen", side_effect=AssertionError("unexpected process")):
            for ids in (b"", b"b" * 64 + b"\n", (first + "\n" + first + "\n").encode()):
                with patch.object(subprocess, "check_output", return_value=ids) as docker:
                    with self.assertRaises(Invalid), clock.peer(IMAGE, label, clock.Deadline(1), topology=True, join=first):
                        self.fail("unexpected join")
                    self.assertEqual(docker.call_args.args[0][-2:], ["--filter", "label=" + label])
            for bad in ("host", "a" * 12, first + "\n"):
                with self.assertRaises(Invalid), clock.peer(IMAGE, label, clock.Deadline(1), topology=True, join=bad):
                    self.fail("unexpected join")

    def test_each_component_is_required_and_agreement_never_authorizes(self):
        for field in (None, *clock.FIELDS):
            with self.subTest(field=field):
                second = dict(SAMPLE)
                if field:
                    second[field] = sha(b"other") if field.endswith("sha256") else SAMPLE[field] + 1
                events = []

                @contextmanager
                def peer(*_):
                    name = "second" if events else "first"
                    events.append("start " + name)
                    yield SAMPLE if name == "first" else second
                    events.append("finish " + name)

                with patch.object(clock, "peer", peer), patch.object(subprocess, "check_output", return_value=b""):
                    result = clock.compare(IMAGE)
                self.assertEqual(events, ["start first", "start second", "finish second", "finish first"])
                self.assertEqual(result["status"], "MISMATCH" if field else "MATCH")
                self.assertEqual(result["differing_fields"], [field] if field else [])
                self.assertFalse(result["execution_authorized"] or result["host_admitted"] or result["runtime_evidence"])
                self.assertEqual(result["native_trials_run"], 0)

    def test_late_instability_and_unconfirmed_cleanup_are_not_matches(self):
        @contextmanager
        def unstable(*_):
            yield SAMPLE
            raise Invalid("PRIVATE_CANARY")

        for output, status in ((b"", "UNAVAILABLE"), (b"abc\n", "CLEANUP_UNCONFIRMED"),
                (subprocess.TimeoutExpired("PRIVATE_CANARY", 5), "CLEANUP_UNCONFIRMED")):
            with patch.object(clock, "peer", unstable), patch.object(subprocess, "check_output", side_effect=[output]):
                result = clock.compare(IMAGE)
            self.assertEqual(result["status"], status)
            self.assertIsNone(result["differing_fields"])
            self.assertEqual(result["probes_removed"], output == b"")
            self.assertNotIn(b"PRIVATE_CANARY", canonical(result))

    def test_read_rejects_truncated_oversized_and_invalid_clock_records(self):
        good = canonical(SAMPLE)
        for raw in (good, good[:-1], b"X" * 513, canonical(SAMPLE | {"time_ns": True}),
                canonical(SAMPLE | {"kernel_boot_sha256": "bad"}), canonical(SAMPLE | {"extra": 1})):
            read, write = os.pipe()
            with os.fdopen(read, "rb") as stream:
                with os.fdopen(write, "wb") as output:
                    output.write(raw)
                if raw == good:
                    self.assertEqual(clock.receive(stream, clock.Deadline(1)), SAMPLE)
                else:
                    with self.assertRaises(Invalid):
                        clock.receive(stream, clock.Deadline(1))

    def test_topology_frames_require_positive_integer_pid_namespace(self):
        for extra in ({}, {"pid_ns": 0}, {"pid_ns": True}, {"pid_ns": 1}):
            read, write = os.pipe()
            with os.fdopen(read, "rb") as stream:
                with os.fdopen(write, "wb") as output:
                    output.write(canonical(SAMPLE | extra))
                if type(extra.get("pid_ns")) is int and extra["pid_ns"] == 1:
                    self.assertEqual(clock.receive(stream, clock.Deadline(1), True), SAMPLE | extra)
                else:
                    with self.assertRaises(Invalid):
                        clock.receive(stream, clock.Deadline(1), True)

    def test_refuse_mutable_image_before_any_docker_access(self):
        with patch.object(subprocess, "Popen", side_effect=AssertionError("unexpected process")):
            for image in ("probe:latest", "--privileged", IMAGE + "\n", IMAGE[:-1]):
                with self.assertRaises(Invalid):
                    clock.compare(image)
