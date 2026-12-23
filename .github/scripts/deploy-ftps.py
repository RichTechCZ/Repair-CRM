"""Publish a tested CRM revision to the existing Apache installation over FTPS."""

import ftplib
import hashlib
import io
import json
from pathlib import PurePosixPath
import re
import ssl
import subprocess
import sys
import time
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen
from uuid import uuid4


ROOT = "/app"
STAGE = ROOT + "/.crm-htaccess-deploy"
JOURNAL = STAGE + "/plan.json"
SITE = "https://app.servis.expert"
REPOSITORY = "RichTechCZ/Repair-CRM"
REVISION = re.compile(r"[a-f0-9]{40}")
HASH = re.compile(r"[a-f0-9]{64}")
RELEASE_FOLDER = rb"\.crm-release-[a-z0-9-]+"
# The application lives directly in ROOT; the optional folder is the retired layout with release folders.
WEB_RULE = re.compile(rb"(?m)^RewriteRule \^\(([^\r\n]*)\)\$ (?:(" + RELEASE_FOLDER + rb")/\$1|-) \[END\]\r?$")
HOME_RULE = re.compile(rb"(?m)^RewriteRule \^\$ (?:(" + RELEASE_FOLDER + rb")/)?index\.php \[END\]\r?$")
RUNTIME_EXTENSIONS = {".php", ".css", ".js", ".json", ".txt", ".svg", ".png", ".jpg", ".jpeg",
                      ".webp", ".gif", ".ico", ".woff", ".woff2", ".ttf"}
RUNTIME_FOLDERS = ("api", "assets", "includes", "models")
FTP_ATTEMPTS = 6
FTP_RETRY_DELAY = 3
FTP_DROPPED = (OSError, EOFError, ftplib.error_temp, ftplib.error_proto)


def git(*args):
    return subprocess.check_output(["git", *args])


def connect(credentials):
    host, user, password = credentials
    if not user or not password or not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9.-]+", host):
        raise RuntimeError("Invalid local FTPS access settings.")
    ftp = ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=20)
    try:
        ftp.connect(host, 21)
        ftp.auth()
        ftp.login(user, password)
        ftp.prot_p()
    except (OSError, ftplib.Error):
        ftp.close()
        raise RuntimeError("Could not connect or authenticate over verified FTPS.") from None
    return ftp


def already_exists(error):
    return str(error).startswith("550") and "exist" in str(error).lower() and not missing(error)


class ReleaseSession:
    """FTPS session that reconnects after a drop and repeats the interrupted operation.

    A drop can hide the reply to a finished rename, delete or mkdir. On a repeat, the matching
    "missing" or "exists" reply counts as done; callers verify file contents afterwards.
    """

    def __init__(self, credentials):
        self.credentials = credentials
        self.ftp = connect(credentials)

    def __enter__(self):
        return self

    def __exit__(self, *_):
        self.refresh()

    def refresh(self):
        """Close the connection. The next operation opens a new one."""
        if self.ftp is not None:
            self.ftp.close()
            self.ftp = None

    def _run(self, action, finished=None):
        for attempt in range(FTP_ATTEMPTS):
            try:
                if self.ftp is None:
                    self.ftp = connect(self.credentials)
            except RuntimeError:
                if attempt == FTP_ATTEMPTS - 1:
                    raise
            else:
                try:
                    return action(self.ftp)
                except ftplib.error_perm as error:
                    if attempt and finished and finished(error):
                        return None
                    raise
                except FTP_DROPPED:
                    if attempt == FTP_ATTEMPTS - 1:
                        raise
                    self.refresh()
            print("FTPS connection dropped. Reconnecting.", file=sys.stderr, flush=True)
            time.sleep(FTP_RETRY_DELAY * (attempt + 1))

    def retrbinary(self, command, write):
        def download(ftp):
            out = io.BytesIO()
            ftp.retrbinary(command, out.write)
            return out.getvalue()
        write(self._run(download))

    def storbinary(self, command, stream):
        data = stream.read()
        self._run(lambda ftp: ftp.storbinary(command, io.BytesIO(data)))

    def mlsd(self, path):
        return self._run(lambda ftp: list(ftp.mlsd(path)))

    def cwd(self, path):
        self._run(lambda ftp: ftp.cwd(path))

    def rename(self, source, target):
        self._run(lambda ftp: ftp.rename(source, target), missing)

    def delete(self, path):
        self._run(lambda ftp: ftp.delete(path), missing)

    def mkd(self, path):
        self._run(lambda ftp: ftp.mkd(path), already_exists)

    def rmd(self, path):
        self._run(lambda ftp: ftp.rmd(path), missing)


def request(path):
    url = f"{SITE}/{path}?release_check={uuid4().hex}"
    headers = {"Cache-Control": "no-cache", "Accept-Encoding": "identity"}
    try:
        with urlopen(Request(url, headers=headers), timeout=15) as response:
            return response.headers, response.read()
    except HTTPError as error:
        error.close()
        raise


def health():
    headers, data = request("health.php")
    revision = headers.get("X-CRM-Release", "")
    if json.loads(data).get("status") != "ok" or not REVISION.fullmatch(revision):
        raise RuntimeError("Production health did not confirm a managed release.")
    return revision


def verify_health(expected):
    if health() != expected:
        raise RuntimeError(f"Production did not confirm revision {expected}.")


def outage_base(marker):
    """Installed revision for a site that cannot answer health checks because PHP stops with HTTP 500."""
    try:
        request("health.php")
    except HTTPError as error:
        error.close()
        if error.code != 500:
            raise RuntimeError(f"Production health returned HTTP {error.code}, not a PHP outage.") from None
    else:
        raise RuntimeError("Production answers health checks. Use a normal release.")
    revision = json.loads(marker or b"{}").get("revision", "")
    if not REVISION.fullmatch(revision):
        raise RuntimeError("The installed revision marker could not be verified.")
    return revision


def retry_verification(check):
    for attempt in range(5):
        try:
            check()
            return
        except (RuntimeError, URLError, TimeoutError, ConnectionError):
            if attempt == 4:
                raise
            time.sleep(2)


def missing(error):
    return str(error).startswith("550") and "no such file" in str(error).lower()


def read(ftp, path):
    out = io.BytesIO()
    try:
        ftp.retrbinary("RETR " + path, out.write)
    except ftplib.error_perm as error:
        if missing(error):
            return None
        raise
    return out.getvalue()


def put(ftp, path, data):
    ftp.storbinary("STOR " + path, io.BytesIO(data))
    if read(ftp, path) != data:
        raise RuntimeError("Could not verify staged file " + path)


def digest(data):
    return None if data is None else hashlib.sha256(data).hexdigest()


def normalize(data):
    return data.replace(b"\r\n", b"\n")


def runtime(path):
    if path in {".htaccess", "version.json", "robots.txt", "favicon.ico"}:
        return True
    if not re.fullmatch(r"[A-Za-z0-9_-][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_-][A-Za-z0-9_.-]*)*", path):
        return False
    parts = PurePosixPath(path)
    if len(parts.parts) == 1:
        return parts.suffix == ".php"
    return parts.parts[0] in RUNTIME_FOLDERS and parts.suffix in RUNTIME_EXTENSIONS


def public(path):
    return path in {"robots.txt", "favicon.ico"} or (
        "/" not in path and path.endswith(".php")
    ) or (path.startswith("assets/") and not path.endswith((".json", ".php"))) or (
        path.startswith("api/") and path.endswith(".php")
    )


def active_router(ftp):
    router = read(ftp, ROOT + "/.htaccess") or b""
    web = list(WEB_RULE.finditer(router))
    home = list(HOME_RULE.finditer(router))
    if len(home) != 1 or len(web) != 1 or home[0][1] != web[0][2]:
        raise RuntimeError("The production Apache release routing could not be verified.")
    if b"RewriteRule ^\\.crm-(?:release|htaccess) - [F,L]" not in router:
        raise RuntimeError("The production Apache router must deny access to deployment files.")
    folder = home[0][1]
    return ROOT + ("/" + folder.decode("ascii") if folder else ""), router


def update_router(router, routes):
    if not routes:
        return router
    match = WEB_RULE.search(router)
    existing = set(match[1].split(b"|"))
    for path, added in routes.items():
        route = re.escape(path.encode("ascii"))
        if added:
            existing.add(route)
        else:
            existing.discard(route)
    start, end = match.span(1)
    return router[:start] + b"|".join(sorted(existing)) + router[end:]


def config_overlay(live, old, new):
    live, old = normalize(live), normalize(old).rstrip(b"\n")
    if not live.startswith(old + b"\n"):
        raise RuntimeError("Live Apache configuration is different from the tracked baseline.")
    return normalize(new).rstrip(b"\n") + live[len(old):]


def blob(revision, path):
    present = git("ls-tree", "-z", revision, "--", path)
    if not present:
        return None
    if not present.startswith((b"100644 blob ", b"100755 blob ")):
        raise RuntimeError("The release contains a non-regular runtime file: " + path)
    return git("show", f"{revision}:{path}")


def deployment_files(ftp, base, target, active, router):
    if subprocess.run(["git", "merge-base", "--is-ancestor", base, target]).returncode:
        raise RuntimeError("Production revision is not an ancestor of the requested release.")
    paths = git("diff", "--name-only", "--no-renames", "-z", base, target).decode().split("\0")
    if any(path.startswith("migrations/") and not path.endswith(".md") for path in paths):
        raise RuntimeError("Apply the schema release through the production CLI migration path. FTPS cannot run migrations.")
    for path in paths:
        if path.partition("/")[0] in RUNTIME_FOLDERS and not path.endswith(".md") and not runtime(path):
            raise RuntimeError("The release contains an unsupported runtime path: " + path)

    changes = []
    routes = {}
    router_after = router
    for path in filter(runtime, paths):
        old, new = blob(base, path), blob(target, path)
        current = read(ftp, active + "/" + path)
        if path == ".htaccess":
            if old is None or new is None or current is None:
                raise RuntimeError("The production Apache configuration must exist in both revisions.")
            router_after = config_overlay(router, old, new)
            if active == ROOT:
                continue
            updated = config_overlay(current, old, new)
        else:
            normal = lambda data: None if data is None else normalize(data)
            if current != old and (
                PurePosixPath(path).suffix not in {".php", ".css", ".js", ".txt", ".json", ".svg"}
                or normal(current) != normal(old)
            ):
                raise RuntimeError("Unexpected production edits in " + path)
            updated = new
        changes.append((active + "/" + path, current, updated))
        if public(path) and (old is None or new is None):
            routes[path] = new is not None
    router_after = update_router(router_after, routes)
    if router_after != router:
        changes.append((ROOT + "/.htaccess", router, router_after))
    return changes


def clear_stage(ftp, *, complete=False, renew=lambda: None):
    try:
        names = [name for name, facts in ftp.mlsd(STAGE) if facts.get("type") not in {"pdir", "cdir"}]
    except ftplib.error_perm as error:
        if missing(error):
            return
        raise
    if any(not re.fullmatch(r"(?:plan\.json|plan\.pending|restore|probe-[12]|[0-9]+\.(?:new|old))", name)
           for name in names):
        raise RuntimeError("Unexpected content in the FTPS deployment staging directory.")
    if "plan.json" in names:
        if not complete:
            raise RuntimeError("An unfinished deployment has to be recovered first.")
        ftp.delete(JOURNAL)
    for name in names:
        renew()
        if name != "plan.json":
            ftp.delete(STAGE + "/" + name)
    ftp.rmd(STAGE)


def safe_destination(path, active):
    return path == ROOT + "/.htaccess" or (
        path.startswith(active + "/")
        and (runtime(path.removeprefix(active + "/")) or path == active + "/release.json")
    )


def recover(ftp, active, renew=lambda: None):
    raw = read(ftp, JOURNAL)
    if raw is None:
        return
    plan = json.loads(raw)
    if plan["active"] != active or not REVISION.fullmatch(plan["base"]):
        raise RuntimeError("The unfinished deployment belongs to a different production release.")
    files = plan["files"]
    if len({row["path"] for row in files}) != len(files) or any(
        not safe_destination(row["path"], active)
        or any(row[key] is not None and not HASH.fullmatch(row[key]) for key in ("old", "new"))
        for row in files
    ):
        raise RuntimeError("The unfinished deployment journal failed validation.")

    for index in reversed(range(len(files))):
        renew()
        row = files[index]
        path = row["path"]
        current = digest(read(ftp, path))
        if current == row["old"]:
            continue
        if current != row["new"]:
            raise RuntimeError("Cannot roll back unrelated production changes in " + path)
        if row["old"] is None:
            ftp.delete(path)
        else:
            previous = read(ftp, f"{STAGE}/{index}.old")
            if digest(previous) != row["old"]:
                raise RuntimeError("Rollback backup failed verification for " + path)
            put(ftp, STAGE + "/restore", previous)
            ftp.rename(STAGE + "/restore", path)
        if digest(read(ftp, path)) != row["old"]:
            raise RuntimeError("Rollback failed verification for " + path)

    # After an outage release the previous files are verified by hash only: they did not run before either.
    outage = plan.get("outage") is True
    if not outage:
        retry_verification(lambda: verify_health(plan["base"]))
    renew()
    clear_stage(ftp, complete=True, renew=renew)
    print(f"Restored {'files of' if outage else 'and verified'} previous revision {plan['base']}.", flush=True)


def prepare(ftp, active, base, changes, renew=lambda: None, outage=False):
    ftp.mkd(STAGE)
    put(ftp, STAGE + "/probe-1", b"next")
    try:
        request(STAGE.removeprefix(ROOT + "/") + "/probe-1")
    except HTTPError as error:
        error.close()
        if error.code not in (403, 404):
            raise
    else:
        raise RuntimeError("The FTPS staging directory is reachable from the web.")
    put(ftp, STAGE + "/probe-2", b"previous")
    ftp.rename(STAGE + "/probe-1", STAGE + "/probe-2")
    if read(ftp, STAGE + "/probe-2") != b"next":
        raise RuntimeError("The FTPS server did not support replace-by-rename.")
    ftp.delete(STAGE + "/probe-2")

    files = []
    for index, (path, old, new) in enumerate(changes):
        renew()
        if old is not None:
            put(ftp, f"{STAGE}/{index}.old", old)
        if new is not None:
            put(ftp, f"{STAGE}/{index}.new", new)
        files.append({"path": path, "old": digest(old), "new": digest(new)})
    put(ftp, STAGE + "/plan.pending", json.dumps(
        {"active": active, "base": base, "outage": outage, "files": files}).encode())
    ftp.rename(STAGE + "/plan.pending", JOURNAL)


def ensure_parent(ftp, path, active):
    destination = path.rsplit("/", 1)[0]
    for part in destination.removeprefix(active).strip("/").split("/"):
        if not part:
            break
        active += "/" + part
        try:
            ftp.cwd(active)
        except ftplib.error_perm as error:
            if not missing(error):
                raise
            ftp.mkd(active)


def github_json(path):
    url = f"https://api.github.com/repos/{REPOSITORY}/{path}"
    headers = {"Accept": "application/vnd.github+json", "User-Agent": "Repair-CRM-Update-Worker"}
    with urlopen(Request(url, headers=headers), timeout=15) as response:
        return json.load(response)


def assert_current_main(target):
    current = github_json("git/ref/heads/main")["object"]["sha"]
    if current != target:
        raise RuntimeError("main moved during staging. Deploy the latest tested commit.")


def activate(ftp, active, changes, renew=lambda: None):
    for index, (path, old, new) in enumerate(changes):
        renew()
        if read(ftp, path) != old:
            raise RuntimeError("Production changed during deployment: " + path)
        if new is None:
            ftp.delete(path)
        else:
            if old is None:
                ensure_parent(ftp, path, active)
            ftp.rename(f"{STAGE}/{index}.new", path)
        if read(ftp, path) != new:
            raise RuntimeError("Production file failed verification: " + path)


def verify_http(target, active, changes):
    verify_health(target)
    _, login = request("login.php")
    if b'id="login_username"' not in login:
        raise RuntimeError("Production login page smoke check failed.")
    for path, _, new in changes:
        route = path.removeprefix(active + "/")
        if not route.startswith("assets/") or not public(route):
            continue
        try:
            _, content = request(route)
        except HTTPError as error:
            error.close()
            if new is None and error.code in (403, 404):
                continue
            raise
        if content != new:
            raise RuntimeError("Production asset failed HTTP verification: " + path)


def deploy(ftp, target, renew=lambda: None, outage=False):
    active, router = active_router(ftp)
    renew()
    recover(ftp, active, renew)
    clear_stage(ftp, renew=renew)
    marker = active + "/release.json"
    old_marker = read(ftp, marker)
    base = outage_base(old_marker) if outage else health()
    if not old_marker or json.loads(old_marker).get("revision") != base:
        raise RuntimeError("FTPS and HTTPS reported different installed revisions.")
    if base == target:
        if outage:
            raise RuntimeError("The requested revision is already installed and does not run.")
        print(f"Production already serves healthy revision {target}.")
        return

    changes = deployment_files(ftp, base, target, active, router)
    changes.append((marker, old_marker, (json.dumps({"revision": target}) + "\n").encode()))
    renew()
    prepare(ftp, active, base, changes, renew, outage)
    assert_current_main(target)
    if active_router(ftp) != (active, router):
        raise RuntimeError("The hosting router changed during staging.")
    if not outage:
        verify_health(base)
    # Hosting drops long sessions; start the short file swap on a new one.
    ftp.refresh()
    activate(ftp, active, changes, renew)
    retry_verification(lambda: verify_http(target, active, changes))
    renew()
    clear_stage(ftp, complete=True, renew=renew)
    print(f"Production is serving verified revision {target} ({len(changes) - 1} updated files).", flush=True)


def run_release(target, credentials, renew=lambda: None, outage=False):
    if not REVISION.fullmatch(target):
        raise RuntimeError("Invalid production release revision.")
    assert_current_main(target)
    with ReleaseSession(credentials) as ftp:
        try:
            deploy(ftp, target, renew, outage)
        except Exception:
            print("Deployment failed. Checking for an unfinished transaction.", file=sys.stderr, flush=True)
            with ReleaseSession(credentials) as rollback_ftp:
                active, _ = active_router(rollback_ftp)
                renew()
                recover(rollback_ftp, active, renew)
            raise
