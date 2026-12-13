"""Reconcile independent, source-bound peer evidence; no native actor starts."""
import unittest

import contracts as c
import docker_backend as db
from owned_resources import ACTORS
from test_owned_resources import prepared
from test_runtime_admission import changed, context, frames, preparation


def trial_frames(snapshot):
    scope = snapshot["scope"]
    return {role: frames(role, bound={"role": role, "architecture": scope["architecture"],
        "case_id": scope["case_id"], "invocation_sha256": c.sha(c.canonical(scope))}) for role in ACTORS}


class TrialAdmissionTests(unittest.TestCase):
    def test_only_complete_fresh_role_sets_join_under_the_same_policy(self):
        for arch in ("aarch64", "x86_64"):
            registry, _, history, _ = prepared(arch)
            snapshot, config, kernel = registry.snapshot(), preparation(arch), context(arch)
            raw = trial_frames(snapshot)
            result = db.trial_admission(snapshot, config, kernel, raw)
            self.assertEqual({row["container_sha256"] for row in result.values()},
                {snapshot["entries"][role]["reference"]["id"] for role in ACTORS})
            self.assertFalse(any(row["execution_authorized"] or row["runtime_evidence"] for row in result.values()))
            for incomplete in history[:-1]:
                with self.assertRaises(c.Invalid):
                    db.trial_admission(incomplete, config, kernel, raw)
            with self.assertRaisesRegex(c.Invalid, "C0_SIBLING_POLICY"):
                db.trial_admission(snapshot, config, kernel | {"yama_scope": 1},
                    {role: changed(rows, 3, yama_scope=1) for role, rows in raw.items()})
            with self.assertRaisesRegex(c.Invalid, "ADMISSION_BINDING"):
                db.trial_admission(snapshot, config, kernel,
                    raw | {"oracle": changed(raw["oracle"], 0, invocation_sha256=c.sha(b"foreign"))})

    def test_individually_valid_oracle_and_observer_cannot_share_private_namespaces(self):
        registry, _, _, _ = prepared()
        snapshot = registry.snapshot()
        raw = trial_frames(snapshot)
        for key in ("mnt_ns", "net_ns", "cgroup_ns", "ipc_ns"):
            peer = changed(raw["observer"], 0, **{key: c.decode(raw["oracle"][0])[key]})
            with self.subTest(key=key), self.assertRaisesRegex(c.Invalid, "TRIAL_PRIVATE_NAMESPACE"):
                db.trial_admission(snapshot, preparation(), context(), raw | {"observer": peer})
