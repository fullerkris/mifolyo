"""Small integration checks for the separate 276-case, offline-only exercise."""
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import contracts as c
import oracle
import rehearse_suite as suite
from streams import Deadline


class SuiteTests(unittest.TestCase):
    def test_every_selected_cut_and_terminal_state_matches_the_independent_oracle(self):
        for case in c.TRIALS:
            if case.startswith("N."):
                continue
            with self.subTest(case=case):
                cut, end = suite.witnesses(case)
                oracle.held(case, cut)
                if not case.startswith("F."):
                    oracle.completed(case, end)

    def test_loss_paths_close_without_resuming_and_bind_their_journals(self):
        with tempfile.TemporaryDirectory() as folder:
            for index, case in enumerate(case for case in c.TRIALS if case.startswith("F.") and case.endswith(".1")):
                with self.subTest(case=case):
                    token = f"{index + 1:032x}"
                    outcome = suite._pipes(case, token, Path(folder), Deadline(10))
                    self.assertEqual(outcome["status"], "INVALID")
                    self.assertTrue(outcome["cleanup"]["all_owned_absent"])
                    self.assertEqual(outcome["loss"]["after"], suite.plan(case)["after"])
                    journal = (Path(folder) / (token + ".watchdog.jsonl")).read_bytes()
                    self.assertEqual(outcome["journal_sha256"], c.sha(journal))
                    self.assertEqual(outcome["loss"]["evidence_sha256"], c.sha(journal))
                    self.assertEqual(c.decode(journal.splitlines(keepends=True)[-1])["payload"]["reason"],
                        "owner_eof" if case.startswith("F.controller-loss.") else "requested")

    def test_reused_generation_stops_before_second_peer_and_cannot_restart(self):
        with tempfile.TemporaryDirectory() as folder, patch("rehearse_suite.secrets.token_hex", return_value="b" * 32):
            path = Path(folder) / "suite"
            runner = suite.Suite(path)
            with self.assertRaisesRegex(c.Invalid, "SUITE_INVALID"):
                runner.run()
            failed = c.decode((path / "invalid.json").read_bytes())
            first = (path / (c.TRIALS[0] + ".json")).read_bytes()
            self.assertEqual(c.decode(first)["result"]["status"], "REHEARSED")
            self.assertEqual(failed["previous"], c.sha(first))
            self.assertEqual(failed["case_id"], c.TRIALS[1])
            self.assertEqual(failed["completed_cases"], 1)
            self.assertFalse((path / "summary.json").exists())
            with self.assertRaisesRegex(c.Invalid, "SUITE_STATE"):
                runner.run()
            with self.assertRaises(FileExistsError):
                suite.Suite(path).run()

    def test_end_of_budget_and_clock_rollback_prevent_even_the_first_peer(self):
        end = c.LIMITS["suite_ms"] * 1000000
        for elapsed in (-1, end, end - suite.CASE_NS + 1):
            with self.subTest(elapsed=elapsed), tempfile.TemporaryDirectory() as folder:
                path = Path(folder) / "suite"
                runner = suite.Suite(path)
                with patch("rehearse_suite.time.monotonic_ns", return_value=runner.started + elapsed), \
                        patch("rehearse_suite._pipes") as spawn, self.assertRaisesRegex(c.Invalid, "SUITE_INVALID"):
                    runner.run()
                spawn.assert_not_called()
                self.assertEqual(c.decode((path / "invalid.json").read_bytes())["completed_cases"], 0)

    def test_diagnostics_cannot_leak_or_skip_a_broken_case(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / "suite"
            with patch("rehearse_suite._pipes", side_effect=RuntimeError("PRIVATE")) as peer, \
                    self.assertRaisesRegex(c.Invalid, "^SUITE_INVALID$"):
                suite.Suite(path).run()
            peer.assert_called_once()
            self.assertNotIn(b"PRIVATE", (path / "invalid.json").read_bytes())
            self.assertFalse((path / "summary.json").exists())


if __name__ == "__main__":
    unittest.main()
