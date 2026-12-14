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

    def test_refuse_mutable_image_before_any_docker_access(self):
        with patch.object(subprocess, "Popen", side_effect=AssertionError("unexpected process")):
            for image in ("probe:latest", "--privileged", IMAGE + "\n", IMAGE[:-1]):
                with self.assertRaises(Invalid):
                    clock.compare(image)
