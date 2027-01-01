#!/usr/bin/env python3
"""Make the key for the read-only debug view and put it on the live site. The key is never printed.

The key is kept in data/debug.key here (not in git) and on the host. Delete the host's copy to turn the view off.
"""

from __future__ import annotations

import importlib.util
import secrets
import sys
from pathlib import Path

sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[1]
KEY = ROOT / "data" / "debug.key"


def main() -> int:
    spec = importlib.util.spec_from_file_location("deploy", ROOT / "scripts" / "deploy-sftp.py")
    deploy = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(deploy)
    if not KEY.is_file():
        KEY.touch(mode=0o600)
        KEY.write_text(secrets.token_urlsafe(48) + "\n")
    import paramiko

    env = deploy.load_env()
    transport = paramiko.Transport((env["SFTP_HOST"], int(env["SFTP_PORT"])))
    transport.connect(username=env["SFTP_USER"], password=env["SFTP_PASSWORD"])
    try:
        sftp = paramiko.SFTPClient.from_transport(transport)
        target = f"{env['SFTP_REMOTE_PATH'].rstrip('/')}/data/debug.key"
        sftp.putfo(__import__("io").BytesIO(KEY.read_bytes()), target)
        sftp.chmod(target, 0o600)
    finally:
        transport.close()
    print("The key is on the live site. To copy it for the cloud settings:  pbcopy < data/debug.key")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
