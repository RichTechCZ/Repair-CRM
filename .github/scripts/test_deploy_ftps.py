"""Deployment tests with an in-memory FTP server and simulated HTTPS checks."""

import contextlib
import ftplib
import importlib.util
import io
import json
from pathlib import Path, PurePosixPath
import random
from types import SimpleNamespace
import unittest
from unittest.mock import patch
from urllib.error import HTTPError


spec = importlib.util.spec_from_file_location("deploy_ftps", Path(__file__).with_name("deploy-ftps.py"))
deploy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(deploy)

BASE = "a" * 40
TARGET = "b" * 40
ACTIVE = deploy.ROOT
MARKER = ACTIVE + "/release.json"
ROUTER = deploy.ROOT + "/.htaccess"
RULES = (
    r"RewriteRule ^\.crm-(?:release|htaccess) - [F,L]" + "\n"
    "RewriteRule ^$ index.php [END]\n"
    r"RewriteRule ^(assets/old\.css|health\.php|index\.php)$ - [END]" + "\n"
).encode()


class MemoryFTP:
    def __init__(self, files):
        self.files = dict(files)
        self.directories = {"/"}
        for name in files:
            self.directories.update(map(str, PurePosixPath(name).parents))

    def retrbinary(self, command, write):
        path = command.removeprefix("RETR ")
        if path not in self.files:
            raise ftplib.error_perm("550 No such file")
        write(self.files[path])

    def storbinary(self, command, stream):
        path = command.removeprefix("STOR ")
        self.cwd(str(PurePosixPath(path).parent))
        self.files[path] = stream.read()

    def rename(self, source, target):
        self.cwd(str(PurePosixPath(target).parent))
        self.files[target] = self.files.pop(source)

    def mlsd(self, directory):
        self.cwd(directory)
        return [(PurePosixPath(path).name, {"type": "file"}) for path in self.files
                if str(PurePosixPath(path).parent) == directory]

    def mkd(self, directory):
        self.cwd(str(PurePosixPath(directory).parent))
        self.directories.add(directory)

    def cwd(self, directory):
        if directory not in self.directories:
            raise ftplib.error_perm("550 No such file or directory")

    def delete(self, path):
        del self.files[path]

    def rmd(self, directory):
        if self.mlsd(directory):
            raise ftplib.error_perm("550 Directory not empty")
        self.directories.remove(directory)


class DroppingFTP:
    """One connection to a MemoryFTP server that may drop before or after an operation."""

    def __init__(self, server, drop):
        self.server, self.drop, self.alive = server, drop, True

    def close(self):
        self.alive = False

    def __getattr__(self, name):
        def call(*args):
            if not self.alive:
                raise ConnectionResetError("closed session")
            moment = self.drop()
            if moment == "before":
                self.alive = False
                raise ConnectionResetError("dropped before the operation")
            if name == "mkd" and args[0] in self.server.directories:
                raise ftplib.error_perm("550 File exists")
            try:
                result = getattr(self.server, name)(*args)
            except KeyError:
                raise ftplib.error_perm("550 No such file") from None
            if moment == "after":
                self.alive = False
                raise ConnectionResetError("dropped before the reply")
            return result
        return call


class DeploymentTest(unittest.TestCase):
    def setUp(self):
        self.previous = {
            ROUTER: RULES,
            MARKER: json.dumps({"revision": BASE}).encode(),
            ACTIVE + "/index.php": b"previous PHP",
            ACTIVE + "/assets/old.css": b"previous CSS",
            ACTIVE + "/.env": b"runtime settings",
            ACTIVE + "/uploads/receipt.png": b"attachment",
        }
        self.ftp = MemoryFTP(self.previous)
        router_after = deploy.update_router(RULES, {"assets/old.css": False, "assets/new/ui.css": True})
        self.changes = [
            (ACTIVE + "/index.php", b"previous PHP", b"updated PHP"),
            (ACTIVE + "/assets/old.css", b"previous CSS", None),
            (ACTIVE + "/assets/new/ui.css", None, b"new CSS"),
            (ROUTER, RULES, router_after),
            (MARKER, self.previous[MARKER], json.dumps({"revision": TARGET}).encode()),
        ]

    def public_request(self, path):
        if path.startswith(".crm-htaccess-deploy/"):
            raise HTTPError("https://example.test/" + path, 403, "Forbidden", {}, None)
        if path == "health.php":
            revision = json.loads(self.ftp.files[MARKER])["revision"]
            return {"X-CRM-Release": revision}, b'{"status":"ok"}'
        if path == "login.php":
            return {}, b'<input id="login_username">'
        if ACTIVE + "/" + path not in self.ftp.files:
            raise HTTPError("https://example.test/" + path, 404, "Not found", {}, None)
        return {}, self.ftp.files[ACTIVE + "/" + path]

    def test_successful_release_updates_routes_and_preserves_live_storage(self):
        with patch.object(deploy, "request", self.public_request):
            deploy.prepare(self.ftp, ACTIVE, BASE, self.changes)
            deploy.activate(self.ftp, ACTIVE, self.changes)
            deploy.verify_http(TARGET, ACTIVE, self.changes)
            deploy.clear_stage(self.ftp, complete=True)

        self.assertEqual(deploy.active_router(self.ftp), (ACTIVE, self.changes[-2][2]))
        self.assertNotIn(rb"assets/old\.css", self.ftp.files[ROUTER])
        self.assertIn(rb"assets/new/ui\.css", self.ftp.files[ROUTER])
        self.assertEqual(self.ftp.files[ACTIVE + "/.env"], self.previous[ACTIVE + "/.env"])
        self.assertEqual(self.ftp.files[ACTIVE + "/uploads/receipt.png"], b"attachment")

    def test_a_failed_or_interrupted_release_rolls_back_rename_add_and_delete(self):
        with patch.object(deploy, "request", self.public_request):
            deploy.prepare(self.ftp, ACTIVE, BASE, self.changes)
            deploy.activate(self.ftp, ACTIVE, self.changes[:-1])
            deploy.recover(self.ftp, ACTIVE)

        self.assertEqual(self.ftp.files, self.previous)
        self.assertNotIn(deploy.STAGE, self.ftp.directories)

    def test_failed_public_check_after_marker_swap_rolls_back_revision(self):
        with patch.object(deploy, "request", self.public_request):
            deploy.prepare(self.ftp, ACTIVE, BASE, self.changes)
            deploy.activate(self.ftp, ACTIVE, self.changes)
            deploy.recover(self.ftp, ACTIVE)
            deploy.verify_health(BASE)

        self.assertEqual(self.ftp.files, self.previous)

    def run_dropping_release(self, seed, assets_work):
        self.setUp()
        chance = random.Random(seed)

        def public_request(path):
            if not assets_work and path.startswith("assets/"):
                raise RuntimeError("Broken public asset")
            return self.public_request(path)

        with (
            patch.object(deploy, "connect", side_effect=lambda _: DroppingFTP(
                self.ftp, lambda: chance.choice(("before", "after")) if chance.random() < 0.08 else None)),
            patch.object(deploy, "request", public_request),
            patch.object(deploy, "assert_current_main"),
            patch.object(deploy, "deployment_files", return_value=list(self.changes[:-1])),
            patch.object(deploy.time, "sleep"),
            contextlib.redirect_stdout(io.StringIO()),
            contextlib.redirect_stderr(io.StringIO()) as log,
        ):
            if assets_work:
                deploy.run_release(TARGET, ("host", "user", "password"))
            else:
                with self.assertRaisesRegex(RuntimeError, "Broken public asset"):
                    deploy.run_release(TARGET, ("host", "user", "password"))
        self.assertNotIn(deploy.STAGE, self.ftp.directories)
        return log.getvalue().count("Reconnecting")

    def test_release_and_rollback_survive_dropped_connections(self):
        drops = 0
        for seed in range(40):
            with self.subTest(seed=seed):
                drops += self.run_dropping_release(seed, assets_work=True)
                self.assertEqual(json.loads(self.ftp.files[MARKER]), {"revision": TARGET})
                for path, _, new in self.changes[:-1]:
                    self.assertEqual(self.ftp.files.get(path), new)
                drops += self.run_dropping_release(seed, assets_work=False)
                self.assertEqual(self.ftp.files, self.previous)
        self.assertGreater(drops, 100)

    def run_outage_release(self, health_code=500, fixed=True):
        self.setUp()

        def public_request(path):
            revision = json.loads(self.ftp.files[MARKER])["revision"]
            if path == "health.php" and health_code and not (fixed and revision == TARGET):
                raise HTTPError("https://example.test/health.php", health_code, "Error", {}, None)
            return self.public_request(path)

        with (
            patch.object(deploy, "connect", side_effect=lambda _: DroppingFTP(self.ftp, lambda: None)),
            patch.object(deploy, "request", public_request),
            patch.object(deploy, "assert_current_main"),
            patch.object(deploy, "deployment_files", return_value=list(self.changes[:-1])),
            patch.object(deploy.time, "sleep"),
            contextlib.redirect_stdout(io.StringIO()),
            contextlib.redirect_stderr(io.StringIO()),
        ):
            deploy.run_release(TARGET, ("host", "user", "password"), outage=True)

    def test_outage_release_installs_a_fix_and_requires_the_new_revision_to_run(self):
        self.run_outage_release()
        self.assertEqual(json.loads(self.ftp.files[MARKER]), {"revision": TARGET})
        self.assertNotIn(deploy.STAGE, self.ftp.directories)

        with self.assertRaises(HTTPError):
            self.run_outage_release(fixed=False)
        self.assertEqual(self.ftp.files, self.previous)
        self.assertNotIn(deploy.STAGE, self.ftp.directories)

    def test_outage_release_is_refused_unless_php_answers_500(self):
        for code, message in ((None, "Use a normal release"), (503, "not a PHP outage")):
            with self.subTest(code=code), self.assertRaisesRegex(RuntimeError, message):
                self.run_outage_release(health_code=code)
            self.assertEqual(self.ftp.files, self.previous)

    def test_session_stops_when_the_server_stays_unavailable(self):
        with (
            patch.object(deploy, "connect", side_effect=lambda _: DroppingFTP(self.ftp, lambda: "before")) as connect,
            patch.object(deploy.time, "sleep"),
            contextlib.redirect_stderr(io.StringIO()),
            self.assertRaises(ConnectionResetError),
        ):
            deploy.read(deploy.ReleaseSession(("host", "user", "password")), MARKER)
        self.assertEqual(connect.call_count, deploy.FTP_ATTEMPTS)

    def test_first_attempt_reports_a_missing_source(self):
        with patch.object(deploy, "connect", side_effect=lambda _: DroppingFTP(self.ftp, lambda: None)):
            session = deploy.ReleaseSession(("host", "user", "password"))
            for operation in (lambda: session.delete("/none"), lambda: session.rename("/none", "/app/x")):
                with self.assertRaises(ftplib.error_perm):
                    operation()

    def test_rollback_stops_at_unrelated_production_file(self):
        with patch.object(deploy, "request", self.public_request):
            deploy.prepare(self.ftp, ACTIVE, BASE, self.changes)
            self.ftp.files[ACTIVE + "/index.php"] = b"concurrent edit"
            with self.assertRaisesRegex(RuntimeError, "unrelated production changes"):
                deploy.recover(self.ftp, ACTIVE)

        self.assertEqual(self.ftp.files[ACTIVE + "/index.php"], b"concurrent edit")
        self.assertIn(deploy.JOURNAL, self.ftp.files)

    def test_migration_files_stop_before_staging(self):
        with (
            patch.object(deploy.subprocess, "run", return_value=SimpleNamespace(returncode=0)),
            patch.object(deploy, "git", return_value=b"migrations/010_example.sql\0"),
            self.assertRaisesRegex(RuntimeError, "FTPS cannot run migrations"),
        ):
            deploy.deployment_files(self.ftp, BASE, TARGET, ACTIVE, RULES)
        self.assertEqual(self.ftp.files, self.previous)

    def test_release_plan_includes_only_changed_runtime_files_and_routes(self):
        blobs = {
            (BASE, "index.php"): b"previous PHP",
            (TARGET, "index.php"): b"updated PHP",
            (BASE, "assets/old.css"): b"previous CSS",
            (TARGET, "assets/new/ui.css"): b"new CSS",
        }
        with (
            patch.object(deploy.subprocess, "run", return_value=SimpleNamespace(returncode=0)),
            patch.object(deploy, "git", return_value=b"index.php\0assets/old.css\0assets/new/ui.css\0README.md\0"),
            patch.object(deploy, "blob", side_effect=lambda rev, path: blobs.get((rev, path))),
        ):
            self.assertEqual(deploy.deployment_files(self.ftp, BASE, TARGET, ACTIVE, RULES),
                             self.changes[:-1])

    def test_release_plan_rejects_unreviewed_changes_before_writing(self):
        with (
            patch.object(deploy.subprocess, "run", return_value=SimpleNamespace(returncode=0)),
            patch.object(deploy, "git", return_value=b"index.php\0"),
            patch.object(deploy, "blob", side_effect=[b"other baseline", b"updated PHP"]),
            self.assertRaisesRegex(RuntimeError, "Unexpected production edits"),
        ):
            deploy.deployment_files(self.ftp, BASE, TARGET, ACTIVE, RULES)
        self.assertEqual(self.ftp.files, self.previous)

    def test_paths_exclude_credentials_and_persistent_files(self):
        for path in (".env", "ftp.md", "uploads/media.jpg", "backup_db/db.sql",
                     "includes/../../.env", "assets/.secret.php", "api/AGENTS.md"):
            self.assertFalse(deploy.runtime(path), path)
        self.assertFalse(deploy.safe_destination("/app/www/index.php", ACTIVE))
        self.assertTrue(deploy.runtime("assets/icons/mobile.svg"))
        self.assertTrue(deploy.runtime("includes/lang.php"))
        self.assertFalse(deploy.public("includes/lang.php"))

    def test_router_change_is_planned_once_when_the_application_is_in_the_root(self):
        blobs = {BASE: b"Original Apache config\n", TARGET: b"New Apache config\n"}
        router = blobs[BASE] + RULES
        self.ftp.files[ROUTER] = router
        with (
            patch.object(deploy.subprocess, "run", return_value=SimpleNamespace(returncode=0)),
            patch.object(deploy, "git", return_value=b".htaccess\0"),
            patch.object(deploy, "blob", side_effect=lambda rev, path: blobs[rev]),
        ):
            self.assertEqual(deploy.deployment_files(self.ftp, BASE, TARGET, ACTIVE, router),
                             [(ROUTER, router, blobs[TARGET] + RULES)])

    def test_retired_release_folder_layout_is_still_recognized(self):
        folder = ".crm-release-fixture"
        rules = RULES.replace(b"$ index.php", f"$ {folder}/index.php".encode()).replace(
            b"$ - [END]", f"$ {folder}/$1 [END]".encode())
        self.ftp.files[ROUTER] = rules
        self.assertEqual(deploy.active_router(self.ftp), (deploy.ROOT + "/" + folder, rules))
        self.ftp.files[ROUTER] = rules.replace(f"$ {folder}/$1".encode(), b"$ -")
        with self.assertRaisesRegex(RuntimeError, "routing could not be verified"):
            deploy.active_router(self.ftp)

    def test_hosting_rules_survive_tracked_config_update(self):
        baseline = b"Original Apache config\n"
        updated = b"New Apache config\n"
        self.assertEqual(
            deploy.config_overlay(baseline + RULES, baseline, updated),
            updated + RULES,
        )


if __name__ == "__main__":
    unittest.main()
