"""Local worker tests with no credentials or external calls."""

import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import ANY, patch


spec = importlib.util.spec_from_file_location("update_worker", Path(__file__).with_name("update-worker.py"))
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)
REQUEST = {"id": "a" * 32, "revision": "b" * 40, "state": "queued"}
LEASE = "c" * 32


class UpdateWorkerTest(unittest.TestCase):
    def test_remote_request_is_claimed_and_verified_before_install(self):
        credentials = ("ftp.example.test", "test-user", "fixture")
        with (
            patch.object(worker, "queue_request", side_effect=[{"request": REQUEST}, {"lease": LEASE}, {"lease": LEASE}, {}]) as queue,
            patch.object(worker, "fetch_release") as fetch,
            patch.object(worker, "load_ftp_credentials", return_value=credentials),
            patch.object(worker.deploy, "run_release") as install,
        ):
            worker.process_one("fixture-token", Path("state"), Path("credentials"))

        fetch.assert_called_once_with(Path("state"), REQUEST["revision"])
        install.assert_called_once_with(REQUEST["revision"], credentials, ANY)
        self.assertEqual(queue.call_args.args[1], {"id": REQUEST["id"], "lease": LEASE, "state": "succeeded"})

    def test_lost_lease_stops_before_ftps(self):
        with (
            patch.object(worker, "queue_request", side_effect=[{"request": REQUEST}, {"lease": LEASE}, None, None]),
            patch.object(worker, "fetch_release"),
            patch.object(worker.deploy, "run_release") as install,
            self.assertLogs(level="ERROR"),
            self.assertRaisesRegex(RuntimeError, "active release lease"),
        ):
            worker.process_one("fixture-token", Path("state"), Path("credentials"))
        install.assert_not_called()

    def test_unverified_commit_never_reaches_ftps(self):
        with (
            patch.object(worker, "queue_request", side_effect=[{"request": REQUEST}, {"lease": LEASE}, {}]) as queue,
            patch.object(worker, "fetch_release", side_effect=RuntimeError("Quality has not passed")),
            patch.object(worker.deploy, "run_release") as install,
            self.assertLogs(level="ERROR"),
        ):
            worker.process_one("fixture-token", Path("state"), Path("credentials"))

        install.assert_not_called()
        self.assertEqual(queue.call_args.args[1]["state"], "failed")

    def test_worker_uses_only_the_local_ftp_fields(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "fixture.md"
            path.write_text("ftp.example.test\nlogin: deploy\npassword: local\nDB_PASS: ignored\n", encoding="utf-8")
            self.assertEqual(worker.load_ftp_credentials(path), ("ftp.example.test", "deploy", "local"))


if __name__ == "__main__":
    unittest.main()
