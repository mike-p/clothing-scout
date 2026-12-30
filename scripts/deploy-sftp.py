#!/usr/bin/env python3
"""Upload the scout to IONOS without replacing the saved database or config."""

from __future__ import annotations

import os
import stat
import subprocess
import sys
from pathlib import Path

try:
    import paramiko
except ImportError:
    print("Install paramiko: pip3 install paramiko", file=sys.stderr)
    sys.exit(1)

ROOT = Path(__file__).resolve().parents[1]
SKIP_NAMES = {".git", ".DS_Store", "config.php", ".deploy.env", ".local-login", ".production-login", "production-config.php", "scout.sqlite", "scout.sqlite-wal", "scout.sqlite-shm", "scout.sqlite-journal", "cron.log"}
SKIP_DIRS = {".git"}


def load_env() -> dict[str, str]:
    values: dict[str, str] = {}
    for path in (ROOT / ".deploy.env",):
        if not path.is_file():
            continue
        for line in path.read_text().splitlines():
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, _, value = line.partition("=")
            values.setdefault(key.strip(), value.strip().strip("'\""))
    for key in ("SFTP_HOST", "SFTP_USER", "SFTP_PORT", "SFTP_PASSWORD", "SFTP_REMOTE_PATH"):
        if os.environ.get(key):
            values[key] = os.environ[key]
    values.setdefault("SFTP_PORT", "22")
    values.setdefault("SFTP_REMOTE_PATH", "/clothing-scout")
    if values["SFTP_REMOTE_PATH"].strip("/") == "":
        raise SystemExit("Refusing to deploy into the webspace root.")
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


def upload_tree(sftp: paramiko.SFTPClient, local: Path, remote: str) -> None:
    # Allowlist only, so config, data and credentials are never uploaded.
    files = [local / name for name in (".htaccess", "index.php", "cron.php", "robots.txt", "data/.htaccess")]
    for folder in ("includes", "assets"):
        files += sorted(p for p in (local / folder).iterdir() if p.is_file() and p.name not in SKIP_NAMES)
    ensure_dir(sftp, remote)
    for path in files:
        rel = path.relative_to(local)
        remote_path = remote.rstrip("/") + "/" + rel.as_posix()
        ensure_dir(sftp, str(Path(remote_path).parent).replace("\\", "/"))
        sftp.put(str(path), remote_path)
        print("uploaded", rel.as_posix())


def main() -> int:
    env = load_env()
    missing = [key for key in ("SFTP_HOST", "SFTP_USER", "SFTP_PASSWORD") if not env.get(key)]
    if missing:
        print("Missing SFTP settings:", ", ".join(missing), file=sys.stderr)
        return 1

    if subprocess.run(["php", str(ROOT / "scripts" / "check.php")]).returncode != 0:
        print("Checks failed, so nothing was deployed.", file=sys.stderr)
        return 1

    transport = paramiko.Transport((env["SFTP_HOST"], int(env.get("SFTP_PORT", "22"))))
    transport.connect(username=env["SFTP_USER"], password=env["SFTP_PASSWORD"])
    sftp = paramiko.SFTPClient.from_transport(transport)
    assert sftp is not None

    remote = env["SFTP_REMOTE_PATH"]
    upload_tree(sftp, ROOT, remote)

    # Keep an existing remote config and database. Create data/ if needed.
    ensure_dir(sftp, remote.rstrip("/") + "/data")
    try:
        sftp.stat(remote.rstrip("/") + "/data/.htaccess")
    except FileNotFoundError:
        sftp.put(str(ROOT / "data" / ".htaccess"), remote.rstrip("/") + "/data/.htaccess")

    sftp.close()
    transport.close()
    print("Deploy finished. Existing config.php and database were left in place.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
