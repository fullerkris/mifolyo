"""Exercise copy verification using real benign pipe records, never a daemon."""
from copy import deepcopy
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from contracts import Invalid, TRIALS, canonical, sha
import rehearse_suite as suite
from streams import Deadline
import verify_rehearsal as export


def rechain(result, substitute=None):
    """Rebuild the enclosing hashes so rejection must come from fixture replay."""
    metrics = result["metrics"]
    previous = None
    for event in result["receipts"]:
        if event["kind"] == "HELD":
            cut = {"receipt": metrics["held_receipt"], "seen_ns": metrics["held_seen_ns"]}
            event["payload"]["evidence_sha256"] = sha(canonical(cut))
        if event["kind"] == "CLEANUP_REQUIRED":
            event["payload"]["evidence_sha256"] = sha(canonical(metrics))
        if event["kind"] == substitute:
            event["payload"]["evidence_sha256"] = sha(b"other")
        event["previous"] = previous
        previous = sha(canonical(event))


class ExportTests(unittest.TestCase):
    def test_copy_binds_original_acknowledgement_metrics_and_actor_set(self):
        with tempfile.TemporaryDirectory() as folder:
            case, token = TRIALS[0], "1" * 32
            result = suite._pipes(case, token, Path(folder), Deadline(10))
            path = Path(folder) / (token + ".watchdog.jsonl")
            raw = path.read_bytes()
            copy = path.with_suffix(".copy")
            copy.write_bytes(raw)
            self.assertFalse(os.path.samefile(path, copy))
            used = set()
            export.replay(case, token, result, copy.read_bytes(), used)
            self.assertEqual(len(used), 3)
            with self.assertRaisesRegex(Invalid, "EXPORT_REUSED_ACTOR"):
                export.replay(case, token, result, raw, used)
            for change in (lambda r: r.update(journal_identity_sha256="1"*64),
                    lambda r: r["receipts"].pop(), lambda r: r["metrics"].update(held_seen_ns=0),
                    lambda r: r.update(native_trials_run=False), lambda r: r.update(execution_authorized=True)):
                bad = deepcopy(result)
                change(bad)
                with self.subTest(change=change), self.assertRaises(Invalid):
                    export.replay(case, token, bad, raw, set())

    def test_rechained_heartbeat_cannot_substitute_an_admission_or_lifetime(self):
        with tempfile.TemporaryDirectory() as folder:
            case, token = "P3.heartbeat.1", "4" * 32
            result = suite._pipes(case, token, Path(folder), Deadline(10))
            journal = (Path(folder) / (token + ".watchdog.jsonl")).read_bytes()
            export.replay(case, token, result, journal, set())
            self.assertNotIn(b"task_events", canonical(result))
            for key in ("monitor_sha256", "memory_peak", "admitted"):
                bad = deepcopy(result)
                if key == "admitted":
                    bad["receipts"][0]["payload"]["evidence_sha256"] = sha(b"another admission")
                elif key == "memory_peak":
                    bad["metrics"]["memory_peak"]["oracle"] += 1
                else:
                    bad["metrics"][key] = sha(b"another lifetime")
                rechain(bad)
                reason = "EXPORT_ADMISSION" if key == "admitted" else "EXPORT_MONITOR"
                with self.subTest(key=key), self.assertRaisesRegex(Invalid, reason):
                    export.replay(case, token, bad, journal, set())

    def test_rechained_copy_rejects_hidden_fields_expired_times_and_undercharged_wire(self):
        with tempfile.TemporaryDirectory() as folder:
            case, token = "P3.receipt-race.1", "5" * 32
            result = suite._pipes(case, token, Path(folder), Deadline(10))
            journal = (Path(folder) / (token + ".watchdog.jsonl")).read_bytes()
            export.replay(case, token, result, journal, set())
            for reason, change in (
                    ("CLIENT", lambda r: r["metrics"]["client"].update(task_events=["PRIVATE"])),
                    ("CLIENT", lambda r: r["metrics"]["client"].update(complete_after_cut=False)),
                    ("CUT", lambda r: r["metrics"]["held_receipt"].update(artifacts_sha256=sha(b"other"))),
                    ("CUT", lambda r: r["metrics"]["held_receipt"]["payload"].update(boundary_sha256=sha(b"other"))),
                    ("TIMING", lambda r: r["metrics"].update(monitor_collected_ns=2100000000)),
                    ("BUDGET", lambda r: r["totals"].update(frames=r["totals"]["frames"] - 3)),
                    ("BUDGET", lambda r: r["totals"].update(bytes=r["totals"]["bytes"] - 1)),
                    ("BUDGET", lambda r: r["totals"].update(bytes=r["totals"]["bytes"] + 1))):
                bad = deepcopy(result)
                change(bad)
                if reason == "TIMING":
                    bad["cleanup"].update(begin_ns=2101000000, end_ns=2102000000)
                rechain(bad)
                with self.subTest(reason=reason), self.assertRaisesRegex(Invalid, "EXPORT_" + reason):
                    export.replay(case, token, bad, journal, set())

    def test_rechained_intermediate_receipts_must_describe_the_same_peers(self):
        with tempfile.TemporaryDirectory() as folder:
            case, token = "P2.b.7.1", "6" * 32
            result = suite._pipes(case, token, Path(folder), Deadline(10))
            journal = (Path(folder) / (token + ".watchdog.jsonl")).read_bytes()
            export.replay(case, token, result, journal, set())
            for event in result["receipts"]:
                if event["kind"] in ("ADMITTED", "ACTUAL_END", "ABSENCE_VERIFIED"):
                    continue
                bad = deepcopy(result)
                rechain(bad, event["kind"])
                with self.subTest(kind=event["kind"]), self.assertRaisesRegex(Invalid, "EXPORT_EVIDENCE"):
                    export.replay(case, token, bad, journal, set())

    def test_loss_never_becomes_positive_or_changes_trigger_on_copy(self):
        with tempfile.TemporaryDirectory() as folder:
            case, token = "F.controller-loss.1", "2" * 32
            result = suite._pipes(case, token, Path(folder), Deadline(10))
            raw = (Path(folder) / (token + ".watchdog.jsonl")).read_bytes()
            export.replay(case, token, result, raw, set())
            with self.assertRaises(Invalid):
                export.replay(case, token, result | {"status": "REHEARSED"}, raw, set())
            with self.assertRaises(Invalid):
                export.replay(case, token, result, raw.replace(b"owner_eof", b"requested"), set())
            with self.assertRaises(Invalid):
                export.replay(case, "3" * 32, result, raw, set())

    def test_manifest_is_reconstructed_in_linux_glob_order(self):
        files = {"123.watchdog.jsonl": sha(b"c"), "summary.json": sha(b"b"), "P1.pre.1.1.json": sha(b"a")}
        expected = (sha(b"a")+"  ./P1.pre.1.1.json\n"+sha(b"b")+"  ./summary.json\n"+
            sha(b"c")+"  ./123.watchdog.jsonl\n").encode()
        self.assertEqual(export.manifest_digest(files), sha(expected))

    def test_wrong_source_and_partial_export_refuse_before_case_access(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder)
            with patch.object(suite, "_pipes", side_effect=Invalid("CANCELLED")), \
                    patch.dict(os.environ, GITHUB_SHA="a"*40), self.assertRaises(Invalid):
                suite.Suite(path / "out").run()
            fd = os.open(path / "out", os.O_RDONLY | os.O_DIRECTORY)
            try:
                with self.assertRaisesRegex(Invalid, "EXPORT_INTENT"):
                    export.verify(fd, "b"*40, sha(b"manifest"))
                with self.assertRaises(FileNotFoundError):
                    export.verify(fd, "a"*40, sha(b"manifest"))
                (path / "out/summary.json").write_bytes(canonical({"cases": [], "completed_ns": 2**64 - 1}))
                with self.assertRaisesRegex(Invalid, "EXPORT_DURATION"):
                    export.verify(fd, "a"*40, sha(b"manifest"))
            finally:
                os.close(fd)

    def test_export_reader_refuses_redirects_devices_links_and_oversize_files(self):
        with tempfile.TemporaryDirectory() as folder:
            folder = Path(folder)
            record = folder / "case.json"
            record.write_bytes(b"abc")
            (folder / "link").symlink_to(record)
            os.mkfifo(folder / "pipe")
            fd = os.open(folder, os.O_RDONLY | os.O_DIRECTORY)
            try:
                self.assertEqual(export.read_file(fd, record.name, 3), b"abc")
                with self.assertRaises(Invalid):
                    export.read_file(fd, record.name, 2)
                with self.assertRaises(OSError):
                    export.read_file(fd, "link", 4)
                with self.assertRaises(Invalid):
                    export.read_file(fd, "pipe", 4)
                os.link(record, folder / "hard")
                with self.assertRaises(Invalid):
                    export.read_file(fd, record.name, 4)
            finally:
                os.close(fd)
