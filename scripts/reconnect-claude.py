#!/usr/bin/env python3
"""Reconnect Claude on the live scout after the usage limit has tripped."""

from __future__ import annotations

import importlib.util
from pathlib import Path

import paramiko

spec = importlib.util.spec_from_file_location("deploy", Path(__file__).with_name("deploy-sftp.py"))
deploy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(deploy)

PHP = """<?php
require 'includes/bootstrap.php';
echo 'Previous lock: ', claude_lock() ?: 'none', "\\n";
db()->exec('DELETE FROM claude_usage');
setting_set('claude_locked', '');
echo 'Claude is ', claude_available() ? 'connected' : 'still off (check the API key)', "\\n";
"""


def main() -> None:
    env = deploy.load_env()
    client = paramiko.SSHClient()
    client.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    client.connect(env["SFTP_HOST"], int(env["SFTP_PORT"]), env["SFTP_USER"], env["SFTP_PASSWORD"], look_for_keys=False, allow_agent=False)
    folder = env["SFTP_REMOTE_PATH"].strip("/")
    stdin, stdout, stderr = client.exec_command(f"cd {folder} && /usr/bin/php8.3-cli", timeout=60)
    stdin.write(PHP)
    stdin.channel.shutdown_write()
    print(stdout.read().decode(), stderr.read().decode())
    client.close()


if __name__ == "__main__":
    main()
