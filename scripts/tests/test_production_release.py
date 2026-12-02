"""Offline production-contract and maintenance/restore failure-path regressions."""
from contextlib import ExitStack
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import tarfile
import tempfile
import unittest
from unittest.mock import patch

from production_fixture import configuration, ROOT

spec = importlib.util.spec_from_file_location("production", ROOT / "scripts/production.py")
production = importlib.util.module_from_spec(spec)
spec.loader.exec_module(production)


class ProductionReleaseTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp = tempfile.TemporaryDirectory(prefix="mifolyo-production-contract-")
        cls.directory = Path(cls.temp.name)
        cls.env_file = configuration(cls.directory / "config")
        cls.project = "mifolyo-production-rehearsal-tests"
        cls.model = production.Production(cls.env_file, cls.project).config

    @classmethod
    def tearDownClass(cls):
        cls.temp.cleanup()

    def app(self):
        app = object.__new__(production.Production)
        app.project, app.env_file, app.env_dir = self.project, self.env_file, self.env_file.parent
        app.config = json.loads(json.dumps(self.model))
        app.settings = production.validate(app.config, app.project)
        app.override = None
        return app

    def test_real_compose_preserves_deployed_contract(self):
        settings = production.validate(self.model, self.project)
        self.assertEqual(settings["port"], 18480)
        self.assertEqual(self.model["services"]["forum-engine"]["environment"]["QUEUE_CONNECTION"], "sync")
        self.assertEqual(self.model["services"]["query-engine"]["environment"]["MONGODB_DATABASE"], "moogle")
        self.assertEqual(set(self.model["volumes"]), {
            "mongo-data", "mongo-config", "postgres-data", "redis-data",
            "query-public", "forum-public", "caddy-data", "caddy-config"})

    def test_credentials_do_not_appear_in_config_output(self):
        result = subprocess.run(["bash", str(ROOT / "scripts/production.sh"), "--env-file", str(self.env_file),
                                 "--project", self.project, "config"], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        for service in ("query-engine", "forum-engine"):
            for key in ("APP_KEY", "DB_PASSWORD", "REDIS_PASSWORD", "MONGODB_URI"):
                value = self.model["services"][service]["environment"].get(key)
                if value:
                    self.assertNotIn(value, result.stdout + result.stderr)

    def test_config_rejects_contract_changes(self):
        cases = [
            ("query-engine", "APP_KEY", "base64:" + "A" * 43 + "="),
            ("forum-engine", "APP_KEY", self.model["services"]["query-engine"]["environment"]["APP_KEY"]),
            ("query-engine", "APP_DEBUG", "true"),
            ("query-engine", "MONGODB_DATABASE", "mifolyo_index"),
            ("query-engine", "MONGODB_URI", "mongodb://external.example/"),
            ("query-engine", "SESSION_ENCRYPT", "false"),
            ("query-engine", "REDIS_URL", "redis://external.example:6379"),
            ("forum-engine", "DB_URL", "postgres://external.example/other"),
            ("forum-engine", "DB_USERNAME", "postgres"),
            ("forum-engine", "QUEUE_CONNECTION", "database"),
            ("forum-engine", "SESSION_SECURE_COOKIE", "false"),
        ]
        for service, field, value in cases:
            with self.subTest(service=service, field=field):
                model = json.loads(json.dumps(self.model))
                model["services"][service]["environment"][field] = value
                with self.assertRaises(production.ReleaseError):
                    production.validate(model, self.project)

    def test_config_rejects_public_ports_external_volumes_and_image_mismatch(self):
        changes = [
            lambda c: c["services"]["gateway"]["ports"][0].update(host_ip="0.0.0.0"),
            lambda c: c["services"]["redis"].update(ports=[{"published": "6379"}]),
            lambda c: c["volumes"]["postgres-data"].update(name="another-project-data"),
            lambda c: c["volumes"]["mongo-data"].update(external=True),
            lambda c: c["services"]["mongo"].update(image="mongo:8"),
            lambda c: c["services"]["forum-assets"].update(image="different:release"),
            lambda c: c["services"]["query-engine"].update(platform="linux/arm64"),
        ]
        for change in changes:
            model = json.loads(json.dumps(self.model))
            change(model)
            with self.assertRaises(production.ReleaseError):
                production.validate(model, self.project)

    def test_local_tls_origin_is_rehearsal_only(self):
        model = json.loads(json.dumps(self.model))
        for name in production.APPS:
            model["services"][name]["environment"]["APP_URL"] = "https://operator.localhost:18443"
        model["services"]["forum-engine"]["environment"]["SEARCH_UI_URL"] = "https://operator.localhost:18443"
        production.validate(model, self.project)
        with self.assertRaises(production.ReleaseError):
            production.validate(model, "mifolyo-production")

    def test_help_needs_no_configuration(self):
        result = subprocess.run(["bash", str(ROOT / "scripts/production.sh"), "--help"], capture_output=True)
        self.assertEqual(result.returncode, 0)

    def test_existing_admin_scoped_read_account_can_be_preserved(self):
        model = json.loads(json.dumps(self.model))
        query = model["services"]["query-engine"]["environment"]
        query["MONGODB_URI"] = query["MONGODB_URI"].replace("authSource=moogle", "authSource=admin")
        model["services"]["mongo"]["environment"]["MONGO_QUERY_AUTH_DB"] = "admin"
        production.validate(model, self.project)

    def test_old_compose_fails_before_configuration(self):
        with patch.object(production.Production, "run", return_value="2.29.0") as call:
            with self.assertRaisesRegex(production.ReleaseError, "2.30"):
                production.Production(self.env_file, self.project)
            self.assertEqual(call.call_count, 1)

    def test_ambient_compose_target_is_rejected(self):
        with patch.dict(os.environ, {"COMPOSE_PROJECT_NAME": "another-project"}):
            with self.assertRaisesRegex(production.ReleaseError, "ambient"):
                production.Production(self.env_file, self.project)

    def test_selected_file_wins_over_ambient_image_and_port(self):
        with patch.dict(os.environ, {"PRODUCTION_HTTP_PORT": "29999", "MONGO_IMAGE": "mongo:8"}):
            app = production.Production(self.env_file, self.project)
            self.assertEqual(app.settings["port"], 18480)
            self.assertIn("@sha256:", app.config["services"]["mongo"]["image"])

    def test_backup_wrapper_accepts_explicit_target_after_command(self):
        result = subprocess.run(["bash", str(ROOT / "scripts/production-backup.sh"),
                                 "--env-file", str(self.directory / "missing.env"),
                                 "--project", self.project, "--quiesced"], capture_output=True, text=True)
        self.assertIn("environment file is missing", result.stderr)
        self.assertNotIn("unrecognized arguments", result.stderr)

    def deploy_harness(self, fail=None, asset_exit="0"):
        app, calls = self.app(), []
        images = {name: "sha256:" + ("a" if name.startswith("query") else "b" if name.startswith("forum") else "c") * 64
                  for name in production.SERVICES}

        def compose(*args, **kwargs):
            calls.append(args)
            if fail and fail(args):
                raise production.ReleaseError("injected failure")
            if args[:3] == ("ps", "--all", "--quiet"):
                return "asset-container\n"

        def run(args, **kwargs):
            calls.append(tuple(args))
            if args[:3] == ["docker", "image", "inspect"]:
                return json.dumps([{"Id": args[-1], "Architecture": "amd64"}])
            if args[:2] == ["docker", "wait"]:
                return asset_exit
            raise AssertionError(args)

        stack = ExitStack()
        self.addCleanup(stack.close)
        for method, value in (("image_ids", lambda: images), ("state", lambda name: None),
                              ("application_contract", lambda images: None),
                              ("compose", compose), ("run", run), ("forum_ready", lambda: calls.append(("forum-ready",))),
                              ("check", lambda: calls.append(("check",))),
                              ("manifest", lambda: {"images": images})):
            stack.enter_context(patch.object(app, method, side_effect=value))
        return app, calls, images

    def test_missing_image_never_stops_running_app(self):
        app, calls, _ = self.deploy_harness()
        app.image_ids.side_effect = production.ReleaseError("missing")
        with self.assertRaises(production.ReleaseError):
            app.deploy()
        self.assertEqual(calls, [])

    def test_datastore_image_change_never_stops_running_app(self):
        app, calls, _ = self.deploy_harness()
        app.state.side_effect = lambda name: {"image": "sha256:" + "d" * 64}
        with self.assertRaisesRegex(production.ReleaseError, "datastore"):
            app.deploy()
        self.assertFalse(any(c[0] in ("stop", "up", "run") for c in calls))

    def test_migration_failure_prevents_seed_and_assets(self):
        app, calls, _ = self.deploy_harness(lambda c: "migrate" in c)
        with self.assertRaises(production.ReleaseError):
            app.deploy()
        self.assertFalse(any("db:seed" in c or "query-assets" in c for c in calls))

    def test_seed_failure_prevents_new_assets_and_application(self):
        app, calls, _ = self.deploy_harness(lambda c: "db:seed" in c)
        with self.assertRaises(production.ReleaseError):
            app.deploy()
        self.assertFalse(any(c[0] == "up" and ("query-assets" in c or "query-engine" in c) for c in calls))

    def test_exited_asset_failure_prevents_application_start(self):
        app, calls, _ = self.deploy_harness(asset_exit="1")
        with self.assertRaisesRegex(production.ReleaseError, "asset"):
            app.deploy()
        self.assertFalse(any(c[0] == "up" and "forum-engine" in c for c in calls))

    def test_deployment_orders_migration_seed_assets_forum_then_query(self):
        app, calls, _ = self.deploy_harness()
        app.deploy()
        index = lambda token: next(i for i, c in enumerate(calls) if token in c)
        self.assertLess(index("migrate"), index("db:seed"))
        self.assertLess(index("db:seed"), index("query-assets"))
        self.assertLess(index("forum-ready"), next(i for i, c in enumerate(calls) if c[0] == "up" and "query-engine" in c))
        self.assertEqual(calls[-1], ("check",))

    def test_rollback_does_not_reverse_migrations_or_seed(self):
        app, calls, images = self.deploy_harness()
        app.deploy({"images": images, "project": app.project, "settings": app.settings})
        self.assertFalse(any("migrate" in c or "db:seed" in c for c in calls))
        self.assertIn(("check",), calls)

    def test_rollback_target_mismatch_fails_before_maintenance(self):
        app, calls, images = self.deploy_harness()
        with self.assertRaises(production.ReleaseError):
            app.deploy({"images": images, "project": "other", "settings": app.settings})
        self.assertEqual(calls, [])

    def test_running_writers_reject_quiesced_backup(self):
        app = self.app()
        with tempfile.TemporaryDirectory() as directory, patch.object(app, "state", return_value={"state": {"Running": True}}):
            with self.assertRaisesRegex(production.ReleaseError, "writers"):
                app.backup(directory, True)
            self.assertFalse(list(Path(directory).rglob("COMPLETE")))

    def test_failed_dump_keeps_partial_and_never_marks_complete(self):
        app = self.app()
        with tempfile.TemporaryDirectory() as directory, patch.object(app, "compose", side_effect=production.ReleaseError("dump failed")):
            with self.assertRaises(production.ReleaseError):
                app.backup(directory, False)
            self.assertTrue(list(Path(directory).rglob("*.partial")))
            self.assertFalse(list(Path(directory).rglob("COMPLETE")))

    def backup_fixture(self, directory, unsafe=False):
        directory = Path(directory)
        for name in production.PAYLOADS[:3]:
            (directory / name).write_bytes(b"fixture")
        with tarfile.open(directory / "config.private.tar.gz", "w:gz") as archive:
            for name in ("query", "forum", *production.STORES):
                archive.add(self.env_file.parent / (name + ".env"), arcname="configuration/" + name + ".env")
            if unsafe:
                member = tarfile.TarInfo("../outside")
                member.size = 1
                archive.addfile(member, io.BytesIO(b"x"))
        production.write_json(directory / "manifest.json", {
            "project": "mifolyo-production-rehearsal-original",
            "payloads": {name: production.sha256(directory / name) for name in production.PAYLOADS},
            "images": {},
        })
        (directory / "SHA256SUMS").write_text("".join(
            production.sha256(directory / name) + "  " + name + "\n"
            for name in production.PAYLOADS + ("manifest.json",)))
        (directory / "COMPLETE").write_text(production.sha256(directory / "SHA256SUMS"))

    def test_corrupt_backup_fails_before_any_docker_operation(self):
        app = self.app()
        with tempfile.TemporaryDirectory() as directory, patch.object(app, "compose") as compose:
            self.backup_fixture(directory)
            (Path(directory) / "forum.dump").write_bytes(b"corrupt")
            with self.assertRaisesRegex(production.ReleaseError, "checksum"):
                app.restore(directory)
            compose.assert_not_called()

    def test_restore_refuses_existing_project_containers(self):
        app = self.app()
        with tempfile.TemporaryDirectory() as directory, patch.object(app, "compose", return_value="existing\n") as compose:
            self.backup_fixture(directory)
            with self.assertRaisesRegex(production.ReleaseError, "containers"):
                app.restore(directory)
            self.assertEqual(compose.call_count, 1)

    def test_restore_refuses_existing_volume_before_start(self):
        app = self.app()
        with tempfile.TemporaryDirectory() as directory, patch.object(app, "compose", return_value="") as compose, \
                patch.object(app, "run", return_value=self.project + "_postgres-data\n"):
            self.backup_fixture(directory)
            with self.assertRaisesRegex(production.ReleaseError, "volumes"):
                app.restore(directory)
            self.assertEqual(compose.call_count, 1)

    def test_restore_rejects_archive_traversal_before_start(self):
        app = self.app()
        with tempfile.TemporaryDirectory() as directory, patch.object(app, "compose", return_value="") as compose, \
                patch.object(app, "run", return_value=""):
            self.backup_fixture(directory, unsafe=True)
            with self.assertRaisesRegex(production.ReleaseError, "archive"):
                app.restore(directory)
            self.assertEqual(compose.call_count, 1)


if __name__ == "__main__":
    unittest.main()
