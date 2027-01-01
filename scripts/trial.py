#!/usr/bin/env python3
"""Try one change in its own copy of the scout, so the main folder only ever holds approved work.

  new NAME [--port 8081]  copy this folder and start the copy in Docker
  diff NAME               show what the copy changes
  apply NAME              bring the change into this folder, once approved
  remove NAME             stop the copy and delete it
"""

from __future__ import annotations

import argparse
import os
import re
import shutil
import sqlite3
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TRIALS = ROOT.parent / "clothing-scout-trials"
# Never part of a change: git's files, builds, logs, secrets and data. Without .deploy.env a copy cannot be deployed.
LEFT_OUT = {".git", ".DS_Store", "__pycache__", "xcuserdata", "DerivedData", "build", "config.php", ".env", ".deploy.env"}


def left_out(path: Path) -> bool:
    name = path.name
    if name in LEFT_OUT:
        return True
    return path.parent.name == "data" and name != ".htaccess"


def files(folder: Path) -> set[str]:
    found: set[str] = set()
    for current, folders, names in os.walk(folder):
        here = Path(current)
        folders[:] = [f for f in folders if f not in LEFT_OUT]
        found.update((here / n).relative_to(folder).as_posix() for n in names if not left_out(here / n))
    return found


def copy_files(source: Path, target: Path) -> None:
    for name in files(source):
        (target / name).parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(source / name, target / name)


def copy_database(source: Path, target: Path) -> None:
    """Copy the local database with Claude off and no alert email, so a trial costs and sends nothing."""
    target.parent.mkdir(parents=True, exist_ok=True)
    if not source.is_file():
        return
    old, new = sqlite3.connect(source), sqlite3.connect(target)
    try:
        old.backup(new)
        new.execute("INSERT OR REPLACE INTO settings(key, value) VALUES('claude_locked', 'Trial copy: Claude is off')")
        new.execute("DELETE FROM settings WHERE key IN ('alert_email', 'suggestion_job', 'tweak_job')")
        new.commit()
    finally:
        old.close()
        new.close()


def compose(trial: Path, *arguments: str, port: int = 8081) -> None:
    subprocess.run(["docker", "compose", "-p", f"scout-trial-{trial.name}", *arguments], cwd=trial / "work", env={**os.environ, "SCOUT_PORT": str(port)}, check=True)


def patch(trial: Path) -> bytes:
    base, work = trial / "base", trial / "work"
    out = b""
    for name in sorted(files(base) | files(work)):
        old, new = base / name, work / name
        if old.is_file() and new.is_file() and old.read_bytes() == new.read_bytes():
            continue
        pair = [f"base/{name}" if old.is_file() else "/dev/null", f"work/{name}" if new.is_file() else "/dev/null"]
        result = subprocess.run(["git", "diff", "--no-index", "--binary", *pair], cwd=trial, capture_output=True)
        if result.returncode not in (0, 1):
            raise SystemExit(result.stderr.decode())
        out += result.stdout
    return out


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("command", choices=["new", "diff", "apply", "remove"])
    parser.add_argument("name")
    parser.add_argument("--port", type=int, default=8081)
    parser.add_argument("--no-docker", action="store_true", help="only copy or delete the files")
    args = parser.parse_args()
    if not re.fullmatch(r"[a-z0-9][a-z0-9-]*", args.name):
        parser.error("use lower-case letters, numbers and hyphens for the name")
    if TRIALS.name in ROOT.parts:
        parser.error("run this from the main folder, not from a trial copy")
    trial = TRIALS / args.name

    if args.command == "new":
        if trial.exists():
            parser.error(f"{trial} already exists")
        copy_files(ROOT, trial / "base")
        copy_files(ROOT, trial / "work")
        if (ROOT / "config.php").is_file():
            shutil.copy2(ROOT / "config.php", trial / "work" / "config.php")
        copy_database(ROOT / "data" / "scout.sqlite", trial / "work" / "data" / "scout.sqlite")
        print("Make the change in", trial / "work")
        if not args.no_docker:
            compose(trial, "up", "-d", "--build", port=args.port)
            print(f"Try it at http://localhost:{args.port}")
        return 0

    if not trial.is_dir():
        parser.error(f"there is no trial called {args.name}")
    if args.command == "remove":
        if not args.no_docker:
            compose(trial, "down", "--rmi", "local")
        shutil.rmtree(trial)
        print("Removed", trial)
        if not any(TRIALS.iterdir()):
            TRIALS.rmdir()
        return 0

    change = patch(trial)
    if not change:
        print("The copy has no changes.")
        return 0
    if args.command == "diff":
        sys.stdout.buffer.write(change)
        return 0
    # All or nothing: if this folder has changed the same lines since, nothing is applied.
    saved = trial / "change.patch"
    saved.write_bytes(change)
    if subprocess.run(["git", "apply", "-p2", str(saved)], cwd=ROOT).returncode != 0:
        print(f"Not applied, and this folder is unchanged. Merge {saved} by hand.", file=sys.stderr)
        return 1
    # So a second apply only brings in what has changed since this one.
    shutil.rmtree(trial / "base")
    copy_files(trial / "work", trial / "base")
    print("Applied to", ROOT)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
