"""Offline controls for the independent task-source diagnostic. No real perf calls."""
import ctypes
import errno
import gzip
import os
import struct
import unittest
from unittest.mock import Mock, mock_open, patch

from contracts import Invalid, canonical, sha
import task_sources as sources


CONFIG = (b"# CONFIG_CONNECTOR is not set\nCONFIG_TASKSTATS=y\nCONFIG_PERF_EVENTS=y\n"
          b"CONFIG_EVENT_TRACING=y\nCONFIG_EXTRA=\"PRIVATE_CANARY\"\n")


class SourceTests(unittest.TestCase):
    def test_missing_dependent_option_is_distinct_from_disabled_or_module(self):
        value = sources.build_options(gzip.compress(CONFIG))
        self.assertEqual(value, {"config_sha256": sha(CONFIG), "options": {
            "CONNECTOR": "DISABLED", "PROC_EVENTS": "UNREPORTED", "TASKSTATS": "BUILT_IN",
            "PERF_EVENTS": "BUILT_IN", "EVENT_TRACING": "BUILT_IN"}})
        self.assertNotIn(b"PRIVATE_CANARY", canonical(value))
        raw = CONFIG.replace(b"# CONFIG_CONNECTOR is not set", b"CONFIG_CONNECTOR=m")
        self.assertEqual(sources.build_options(gzip.compress(raw))["options"]["CONNECTOR"], "MODULE")

    def test_ambiguous_or_oversize_config_is_unavailable(self):
        valid = gzip.compress(CONFIG)
        for raw in (valid + valid, valid[:-1], gzip.compress(CONFIG + b"x" * 1048576),
                gzip.compress(CONFIG + b"CONFIG_CONNECTOR=y"), gzip.compress(b"CONFIG_PROC_EVENTS=unknown")):
            with self.subTest(size=len(raw)), self.assertRaises(Invalid):
                sources.build_options(raw)

    def test_trace_ids_and_perf_policy_are_strict_and_bounded(self):
        reader = Mock()
        reader.read.return_value = b"31\n"
        self.assertEqual(sources._trace_id(reader, "fork"), "READABLE")
        reader.read.assert_called_once_with("/sys/kernel/tracing/events/sched/sched_process_fork/id", 16)
        reader.read.return_value = b"-1\n"
        self.assertEqual(sources._paranoid(reader), -1)
        for value in (b"00\n", b"4294967296\n", b"31\n32\n", b"3", b"CANARY", b"+1\n"):
            reader.read.return_value = value
            self.assertEqual(sources._observe(lambda: sources._trace_id(reader, "exit")), "UNAVAILABLE")
            self.assertEqual(sources._observe(lambda: sources._paranoid(reader)), "UNAVAILABLE")

    def test_disabled_self_event_has_no_external_selector_and_closes_even_fd_zero(self):
        # Patching os.close process-wide also intercepts unrelated cleanup
        # (including file finalizers) while the fake descriptor is in use.
        real_close = os.close
        for arch,number in (("aarch64", 241), ("x86_64", 298)):
            with self.subTest(arch=arch), patch("task_sources.ctypes.CDLL") as libc, \
                    patch.object(sources, "os", spec_set=["close"]) as probe_os:
                self.assertIs(os.close, real_close)
                def check(call, attr, pid, cpu, group, flags):
                    self.assertEqual((call, pid, cpu, group, flags), (number, 0, -1, -1, 8))
                    expected = struct.pack("<IIQQQQQ16x", 1, 64, 9, 0, 0, 0, 0x2063)
                    self.assertEqual(ctypes.string_at(attr, 64), expected)
                    return 0
                libc.return_value.syscall.side_effect = check
                self.assertEqual(sources._self_event(arch), "OPENED_DISABLED")
                libc.return_value.syscall.assert_called_once()
                probe_os.close.assert_called_once_with(0)
        with patch("task_sources.ctypes.CDLL") as libc, self.assertRaises(Invalid):
            sources._self_event("arm64")
        libc.assert_not_called()

    def test_denials_are_value_free_and_never_retried(self):
        for code, result in ((errno.EPERM, "EPERM"), (errno.EACCES, "EACCES"), (errno.ENOSYS, "ENOSYS"),
                (errno.EOPNOTSUPP, "EOPNOTSUPP"), (errno.EINVAL, "UNAVAILABLE")):
            with patch("task_sources.ctypes.CDLL") as libc, patch("task_sources.ctypes.get_errno", return_value=code):
                libc.return_value.syscall.return_value = -1
                self.assertEqual(sources._self_event("aarch64"), result)
                libc.return_value.syscall.assert_called_once()

    def inspect(self, *, pid=1, machine=183, security=({}, {}), values=(b"1\n", b"2\n", b"2\n")):
        reader = Mock(architecture="aarch64")
        reader.read.side_effect = values
        reader.security.side_effect = security
        header = struct.pack("<7s9xHHI40x", b"\x7fELF\x02\x01\x01", 3, machine, 1)
        with patch("task_sources.LinuxReader.native_process", return_value=reader), \
                patch("task_sources.os.getpid", return_value=pid), patch("builtins.open", mock_open(read_data=header)), \
                patch("task_sources.read_config", return_value=gzip.compress(CONFIG)), \
                patch("task_sources._self_event", return_value="OPENED_DISABLED") as event:
            result = sources.inspect_sources()
        self.assertFalse(any(result[k] for k in ("native_trials_run", "host_admitted", "execution_authorized",
            "independent_events_verified", "runtime_evidence")))
        self.assertNotIn(b"PRIVATE_CANARY", canonical(result))
        self.assertLessEqual(len(canonical(result)), 1024)
        return result, event.call_count

    def test_successful_reads_and_open_cannot_attest_to_an_event_feed(self):
        result, count = self.inspect()
        self.assertEqual(count, 1)
        self.assertEqual(result["status"], "DIAGNOSTIC_ONLY")
        fields = result["observations"]
        self.assertEqual((fields["fork_id"], fields["exit_id"], fields["perf_self"]),
            ("READABLE", "READABLE", "OPENED_DISABLED"))

    def test_unreadable_trace_files_and_policy_are_distinct(self):
        result, _ = self.inspect(values=(FileNotFoundError(), PermissionError(), OSError("PRIVATE_CANARY")))
        fields = result["observations"]
        self.assertEqual((fields["fork_id"], fields["exit_id"], fields["perf_event_paranoid"]),
            ("MISSING", "DENIED", "UNAVAILABLE"))

    def test_abi_or_confinement_failure_prevents_or_discards_probe(self):
        for args, calls in (({"machine": 62}, 0), ({"pid": 2}, 0), ({"security": (Invalid("PRIVATE_CANARY"),)}, 0),
                ({"security": ({}, {"replacement": True})}, 1)):
            result, count = self.inspect(**args)
            self.assertEqual(count, calls)
            self.assertEqual(result["status"], "UNAVAILABLE")
            self.assertIsNone(result["observations"])
