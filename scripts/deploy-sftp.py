#!/usr/bin/env python3
"""Back up the live database, then upload what has changed. Puts the old version back if the site stops loading."""

from __future__ import annotations

import difflib
import io
import json
import os
import posixpath
import re
import sqlite3
import subprocess
import sys
import time
import urllib.request
from contextlib import contextmanager
from datetime import date, timedelta
from pathlib import Path

try:
    import paramiko
except ImportError:
    print("Install paramiko: pip3 install paramiko", file=sys.stderr)
    sys.exit(1)

ROOT = Path(__file__).resolve().parents[1]
# The public site's checkout, next to this one, holds the login for the same hosting account.
SHARED_ENV = ROOT.parent / "Mikes-Website" / ".deploy.env"
LOGIN_KEYS = ("SFTP_HOST", "SFTP_PORT", "SFTP_USER", "SFTP_PASSWORD")
SKIP_NAMES = {".git", ".DS_Store", "config.php", ".deploy.env", ".local-login", ".production-login", "production-config.php", "scout.sqlite", "scout.sqlite-wal", "scout.sqlite-shm", "scout.sqlite-journal", "cron.log"}


# Backups kept: the newest few, plus the last one from each recent day.
KEEP_NEWEST = 5
KEEP_DAYS = 7
# Off until Mike has agreed the first files to go. Until then old backups are only listed.
TIDY_DELETES = False
BACKUP_NAME = re.compile(r"live-backup-(\d{4}-\d{2}-\d{2})(?:-(\d{4}|\d{6}))?\.sqlite")


@contextmanager
def timed(step: str):
    """Say how long a step took, so it is clear where a slow deploy spends its time."""
    started = time.monotonic()
    try:
        yield
    finally:
        print(f"[{step}: {time.monotonic() - started:.1f}s]", flush=True)


def show_changes(name: str, live: bytes | None, new: bytes | None) -> None:
    """Print what a deploy would change in one file, line by line."""
    try:
        before = (live or b"").decode("utf-8").splitlines()
        after = (new or b"").decode("utf-8").splitlines()
        if "\0" in "".join(before + after):
            raise UnicodeError
    except UnicodeError:
        print(f"{name}: not text, {len(live or b'')} to {len(new or b'')} bytes")
        return
    for line in difflib.unified_diff(before, after, f"live/{name}", f"new/{name}", lineterm=""):
        print(line)


def backups_to_remove(names: list[str], today: date) -> list[str]:
    """The live database backups that are neither among the newest nor the last of a recent day."""
    found = []
    for name in names:
        match = BACKUP_NAME.fullmatch(name)
        if match:
            found.append((match[1], (match[2] or "").ljust(6, "0"), name))
    found.sort(reverse=True)
    keep = {name for _, _, name in found[:KEEP_NEWEST]}
    recent = {(today - timedelta(days=back)).isoformat() for back in range(KEEP_DAYS)}
    for day, _, name in found:
        if day in recent:
            keep.add(name)
            recent.discard(day)
    return sorted(name for _, _, name in found if name not in keep)


def tidy_backups(folder: Path) -> None:
    old = backups_to_remove([p.name for p in folder.glob("live-backup-*.sqlite")], date.today())
    if old and not TIDY_DELETES:
        print("Old backups that would be removed (nothing was):", ", ".join(old))
        return
    for name in old:
        for suffix in ("", "-wal", "-shm"):
            (folder / (name + suffix)).unlink(missing_ok=True)
    if old:
        print("Removed old backups:", ", ".join(old))


def read_env(path: Path) -> dict[str, str]:
    values: dict[str, str] = {}
    if path.is_file():
        for line in path.read_text().splitlines():
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, _, value = line.partition("=")
            values.setdefault(key.strip(), value.strip().strip("'\""))
    return values


def load_env() -> dict[str, str]:
    values = read_env(ROOT / ".deploy.env")
    # Only the login is shared. The other file's folder and address belong to the main site.
    values.update({key: value for key, value in read_env(SHARED_ENV).items() if key in LOGIN_KEYS and value})
    for key in ("SFTP_HOST", "SFTP_USER", "SFTP_PORT", "SFTP_PASSWORD", "SFTP_REMOTE_PATH", "SITE_URL"):
        if os.environ.get(key):
            values[key] = os.environ[key]
    values.setdefault("SFTP_PORT", "22")
    values.setdefault("SITE_URL", "https://mike-p.co.uk/clothing-scout/")
    # No default: the folder must be named, and must not resolve to the top of the web space.
    if posixpath.normpath("/" + values.get("SFTP_REMOTE_PATH", "")).strip("/") == "":
        raise SystemExit("Nothing was deployed. Set SFTP_REMOTE_PATH in the scout's .deploy.env to its own folder, not the webspace root.")
    return values


def ensure_dir(sftp: paramiko.SFTPClient, remote: str) -> None:
    parts = [part for part in remote.split("/") if part]
    current = ""
    for part in parts:
        current += "/" + part
        try:
            sftp.stat(current)
        except FileNotFoundError:
            sftp.mkdir(current)


def local_files() -> dict[str, bytes]:
    # Allowlist only, so config, data and credentials are never uploaded.
    paths = [ROOT / name for name in (".htaccess", "index.php", "cron.php", "robots.txt", "data/.htaccess")]
    for folder in ("includes", "assets"):
        paths += sorted(p for p in (ROOT / folder).iterdir() if p.is_file() and p.name not in SKIP_NAMES)
    files = {p.relative_to(ROOT).as_posix(): p.read_bytes() for p in paths}
    # Pages that use new code go last, so they never run ahead of it.
    return dict(sorted(files.items(), key=lambda item: item[0] in ("index.php", "cron.php")))


def read_remote(sftp: paramiko.SFTPClient, path: str) -> bytes | None:
    try:
        with sftp.open(path) as handle:
            return handle.read()
    except FileNotFoundError:
        return None


def backup_database(sftp: paramiko.SFTPClient, remote: str) -> None:
    """Copy the live database to data/ on this computer and check the copy is sound."""
    target = ROOT / "data" / f"live-backup-{time.strftime('%Y-%m-%d-%H%M%S')}.sqlite"
    found = False
    for suffix in ("", "-wal", "-shm"):
        part = Path(str(target) + suffix)
        try:
            sftp.get(f"{remote}/data/scout.sqlite{suffix}", str(part))
            part.chmod(0o600)
            found = True
        except FileNotFoundError:
            part.unlink(missing_ok=True)
    if not found:
        print("No live database yet, so there is nothing to back up.")
        return
    db = sqlite3.connect(target)
    try:
        if db.execute("PRAGMA integrity_check").fetchone()[0] != "ok":
            raise SystemExit("The backup is damaged, so nothing was deployed.")
        row = db.execute("SELECT value FROM settings WHERE key = 'suggestion_job'").fetchone()
        job = json.loads(row[0]) if row else {}
    finally:
        db.close()
    print("Backed up the live database to", target.relative_to(ROOT))
    if isinstance(job, dict) and job.get("state") in ("queued", "running") and time.time() - job.get("started", 0) < 300:
        raise SystemExit("A search is running on the live site, so nothing was deployed. Try again in a few minutes.")


def put_files(sftp: paramiko.SFTPClient, remote: str, files: dict[str, bytes | None]) -> None:
    """Upload everything beside the live files first, then swap it in. None removes a file."""
    for name, content in files.items():
        if content is not None:
            ensure_dir(sftp, str(Path(f"{remote}/{name}").parent))
            sftp.putfo(io.BytesIO(content), f"{remote}/{name}.new")
            try:
                mode = sftp.stat(f"{remote}/{name}").st_mode & 0o777
            except FileNotFoundError:
                mode = 0o644
            sftp.chmod(f"{remote}/{name}.new", mode)
    for name, content in files.items():
        if content is not None:
            sftp.posix_rename(f"{remote}/{name}.new", f"{remote}/{name}")
    for name, content in files.items():
        if content is None:
            try:
                sftp.remove(f"{remote}/{name}")
            except FileNotFoundError:
                pass


def site_problem(url: str) -> str:
    """Load the login page, which runs all the scout's code and opens the database."""
    try:
        request = urllib.request.Request(url.rstrip("/") + "/login", headers={"User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(request, timeout=20) as reply:
            body = reply.read().decode("utf-8", "replace")
    except Exception as error:  # noqa: BLE001
        return str(error)
    return "" if "Password" in body and "atal error" not in body else "the login page did not look right"


def main() -> int:
    env = load_env()
    missing = [key for key in ("SFTP_HOST", "SFTP_USER", "SFTP_PASSWORD") if not env.get(key)]
    if missing:
        print("Missing SFTP settings:", ", ".join(missing), file=sys.stderr)
        return 1

    with timed("checks"):
        passed = subprocess.run(["php", str(ROOT / "scripts" / "check.php")]).returncode == 0
    if not passed:
        print("Checks failed, so nothing was deployed.", file=sys.stderr)
        return 1

    transport = paramiko.Transport((env["SFTP_HOST"], int(env["SFTP_PORT"])))
    try:
        with timed("connect"):
            transport.connect(username=env["SFTP_USER"], password=env["SFTP_PASSWORD"])
            sftp = paramiko.SFTPClient.from_transport(transport)
        assert sftp is not None
        return deploy(sftp, env["SFTP_REMOTE_PATH"].rstrip("/"), env["SITE_URL"], "--dry-run" in sys.argv)
    finally:
        transport.close()


def deploy(sftp: paramiko.SFTPClient, remote: str, url: str, dry_run: bool) -> int:
    with timed("compare with live"):
        files = local_files()
        before = {name: read_remote(sftp, f"{remote}/{name}") for name in files}
        changes: dict[str, bytes | None] = {name: content for name, content in files.items() if before[name] != content}
        # Code that no longer exists here should not linger on the site.
        try:
            live_code = sftp.listdir(f"{remote}/includes")
        except FileNotFoundError:
            live_code = []
        for name in sorted(live_code):
            if name.endswith(".php") and f"includes/{name}" not in files:
                before[f"includes/{name}"] = read_remote(sftp, f"{remote}/includes/{name}")
                changes[f"includes/{name}"] = None
    for name, content in changes.items():
        print("remove" if content is None else "upload", name)
    if not changes:
        print("The live site already matches. Nothing to deploy.")
        return 0
    if dry_run:
        for name, content in changes.items():
            show_changes(name, before[name], content)
        print("Dry run, so nothing was changed.")
        return 0

    with timed("database backup"):
        backup_database(sftp, remote)
    try:
        with timed("upload"):
            put_files(sftp, remote, changes)
        with timed("site check"):
            problem = site_problem(url)
    except Exception as error:  # noqa: BLE001
        problem = str(error)
    if problem:
        put_files(sftp, remote, {name: before[name] for name in reversed(list(changes))})
        print(f"Put the old version back, because {problem}. The database was not touched.", file=sys.stderr)
        return 1
    print("Deploy finished and the site loads. config.php and the database were left in place.")
    # Only after a good deploy, and a tidy that fails must not look like a failed deploy.
    try:
        tidy_backups(ROOT / "data")
    except OSError as error:
        print("Old backups were not tidied:", error)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
