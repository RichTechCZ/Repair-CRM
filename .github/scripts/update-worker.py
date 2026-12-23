"""Local CRM release worker. Hosting credentials stay on this computer."""

import argparse
import hashlib
import importlib.util
import json
import logging
import os
from pathlib import Path
import re
import secrets
import subprocess
import time
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPRedirectHandler, Request, build_opener


spec = importlib.util.spec_from_file_location("deploy_ftps", Path(__file__).with_name("deploy-ftps.py"))
deploy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(deploy)

QUEUE_URL = deploy.SITE + "/api/run_update.php"
CREDENTIAL_FIELDS = (r"^(ftp\.[^\s]+)\s*$", r"^login:[ \t]*(\S+)[ \t]*$", r"^password:[ \t]*(\S+)[ \t]*$")


class QueueRedirectHandler(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        # Never forward the worker token during a redirect.
        return None


def initialize(state):
    state.mkdir(parents=True, exist_ok=True)
    path = state / "worker.token"
    if not path.exists():
        token = secrets.token_hex(32)
        descriptor = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, "w", encoding="ascii") as handle:
            handle.write(token + "\n")
    print("CRM_UPDATE_WORKER_TOKEN_HASH=" + hashlib.sha256(read_token(state).encode()).hexdigest())


def read_token(state):
    token = (state / "worker.token").read_text(encoding="ascii").strip()
    if not re.fullmatch(r"[a-f0-9]{64}", token):
        raise RuntimeError("Run the worker with --init to create a local token.")
    return token


def load_ftp_credentials(path):
    data = path.read_text(encoding="utf-8-sig")
    fields = [re.search(pattern, data, re.M) for pattern in CREDENTIAL_FIELDS]
    if any(match is None for match in fields):
        raise RuntimeError("The local FTPS credentials file is missing a required field.")
    return tuple(match[1] for match in fields)


def queue_request(token, payload=None):
    headers = {"X-CRM-Update-Worker": token, "Accept": "application/json"}
    data = urlencode(payload).encode() if payload is not None else None
    opener = build_opener(QueueRedirectHandler)
    try:
        with opener.open(Request(QUEUE_URL, data=data, headers=headers), timeout=15) as response:
            result = json.load(response)
    except HTTPError as error:
        error.close()
        if error.code == 409:
            return None
        raise RuntimeError(f"The CRM update queue returned HTTP {error.code}.") from None
    if not result.get("success"):
        raise RuntimeError("CRM did not accept the worker request.")
    return result


def fetch_release(state, target):
    if not deploy.REVISION.fullmatch(target):
        raise RuntimeError("Invalid requested revision.")
    url = f"https://github.com/{deploy.REPOSITORY}.git"
    mirror = state / "source.git"
    if not mirror.is_dir():
        subprocess.run(["git", "init", "--bare", str(mirror)], check=True, capture_output=True)
    os.environ["GIT_DIR"] = str(mirror)
    subprocess.run(
        ["git", "fetch", "--no-tags", url, "+refs/heads/main:refs/heads/main"],
        check=True, capture_output=True,
    )
    if deploy.git("rev-parse", "refs/heads/main").decode().strip() != target:
        raise RuntimeError("The queued revision is no longer the latest GitHub main revision.")
    runs = deploy.github_json(
        f"actions/workflows/quality.yml/runs?branch=main&event=push&status=success&head_sha={target}&per_page=1"
    ).get("workflow_runs", [])
    if not runs or runs[0].get("head_sha") != target or runs[0].get("conclusion") != "success":
        raise RuntimeError("Quality has not passed for the requested GitHub revision.")


def process_one(token, state, credentials):
    request = queue_request(token)["request"]
    if not request:
        return
    request_id = request.get("id", "")
    revision = request.get("revision", "")
    if not re.fullmatch(r"[a-f0-9]{32}", request_id) or not deploy.REVISION.fullmatch(revision):
        raise RuntimeError("CRM returned an invalid release request.")
    claimed = queue_request(token, {"id": request_id, "state": "running"})
    if claimed is None:
        return
    lease = claimed.get("lease") or ""
    if not re.fullmatch(r"[a-f0-9]{32}", lease):
        raise RuntimeError("CRM returned an invalid release lease.")
    next_renewal = 0

    def renew():
        nonlocal next_renewal
        if time.monotonic() < next_renewal:
            return
        response = queue_request(token, {"id": request_id, "lease": lease, "state": "running"})
        if not response or response.get("lease") != lease:
            raise RuntimeError("The release lease is no longer active.")
        next_renewal = time.monotonic() + 300

    state_name = "failed"
    try:
        logging.info("Installing requested revision %s", revision)
        fetch_release(state, revision)
        renew()
        deploy.run_release(revision, load_ftp_credentials(credentials), renew)
        state_name = "succeeded"
    except Exception as error:
        logging.error("Release %s failed: %s", revision, error)
    finally:
        if queue_request(token, {"id": request_id, "lease": lease, "state": state_name}) is None:
            raise RuntimeError("CRM could not confirm the result for the active release lease.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--state", type=Path, default=Path.home() / ".crm-update-worker")
    parser.add_argument("--credentials", type=Path, default=Path("ftp.md"))
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--init", action="store_true")
    mode.add_argument("--watch", action="store_true")
    mode.add_argument("--bootstrap", metavar="COMMIT")
    parser.add_argument("--outage", action="store_true",
                        help="with --bootstrap: release a fix while production PHP answers HTTP 500")
    args = parser.parse_args()
    if args.outage and not args.bootstrap:
        parser.error("--outage requires --bootstrap COMMIT")
    state = args.state.resolve()
    if args.init:
        initialize(state)
        return
    state.mkdir(parents=True, exist_ok=True)
    logging.basicConfig(filename=state / "worker.log", level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    if args.bootstrap:
        fetch_release(state, args.bootstrap)
        deploy.run_release(args.bootstrap, load_ftp_credentials(args.credentials), outage=args.outage)
        return

    token = read_token(state)
    while True:
        try:
            process_one(token, state, args.credentials)
        except Exception as error:
            logging.error("Could not process the CRM release queue: %s", error)
            if not args.watch:
                raise
        if not args.watch:
            return
        time.sleep(15)


if __name__ == "__main__":
    main()
