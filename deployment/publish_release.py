#!/usr/bin/env python3
"""
Upload a built app release to fin.elhadary.net and publish it in mobile_app_releases.

Example:
  python deployment/publish_release.py \
    --host fin.elhadary.net \
    --user myserver \
    --password '***' \
    --platform windows \
    --version 1.1.2 \
    --build 4 \
    --file C:/path/to/finmobile_windows_v1.1.2_b4.zip
"""

from __future__ import annotations

import argparse
import base64
import json
import os
import posixpath
import random
import re
import shlex
import sys
from dataclasses import dataclass
from datetime import datetime, UTC

import paramiko


DEFAULT_REMOTE_ROOT = "/var/www/html"
DEFAULT_BASE_URL = "https://fin.elhadary.net"
ALLOWED_PLATFORMS = {"android", "ios", "windows", "linux", "macos"}


def _fail(message: str, code: int = 1) -> "None":
    print(f"[ERROR] {message}", file=sys.stderr)
    raise SystemExit(code)


def _run_remote(ssh: paramiko.SSHClient, command: str, *, check: bool = True) -> tuple[int, str, str]:
    stdin, stdout, stderr = ssh.exec_command(command)
    exit_code = stdout.channel.recv_exit_status()
    out = stdout.read().decode("utf-8", "ignore")
    err = stderr.read().decode("utf-8", "ignore")
    if check and exit_code != 0:
        _fail(f"Remote command failed ({exit_code}): {command}\n{err.strip()}")
    return exit_code, out, err


def _safe_version(version: str) -> str:
    cleaned = version.strip()
    if not re.fullmatch(r"\d+(?:\.\d+){0,3}", cleaned):
        _fail("Invalid version format. Use semantic numeric form like 1.1.2")
    return cleaned


@dataclass(frozen=True)
class PublishResult:
    platform: str
    version: str
    build: int
    remote_upload_path: str
    remote_public_path: str
    download_url: str
    sha256: str
    size: int
    release_json: str


def publish_release(
    *,
    host: str,
    user: str,
    password: str,
    platform: str,
    version: str,
    build: int,
    local_file: str,
    base_url: str,
    remote_root: str,
    force_update: bool,
    min_supported_version: str | None,
    min_supported_build: int | None,
    release_notes: str,
) -> PublishResult:
    if platform not in ALLOWED_PLATFORMS:
        _fail(f"Unsupported platform: {platform}")

    version = _safe_version(version)
    if build <= 0:
        _fail("Build number must be > 0")

    local_file = os.path.abspath(local_file)
    if not os.path.isfile(local_file):
        _fail(f"Local file not found: {local_file}")

    ext = os.path.splitext(local_file)[1].lower().lstrip(".")
    if not ext:
        _fail("File extension is required.")

    min_ver = _safe_version(min_supported_version) if min_supported_version else version
    min_build = min_supported_build if min_supported_build and min_supported_build > 0 else build
    if min_build > build:
        min_build = build

    timestamp = datetime.now(UTC).strftime("%Y%m%d_%H%M%S")
    rnd = "".join(random.choice("0123456789abcdef") for _ in range(12))
    upload_name = f"release_{timestamp}_{rnd}.{ext}"
    public_name = f"finmobile_{platform}_v{version}_b{build}_{timestamp}.{ext}"

    upload_dir = posixpath.join(remote_root, "uploads", "app-releases", platform)
    public_dir = posixpath.join(remote_root, "downloads")
    remote_upload_path = posixpath.join(upload_dir, upload_name)
    remote_public_path = posixpath.join(public_dir, public_name)
    file_path_rel = f"uploads/app-releases/{platform}/{upload_name}"
    download_url = f"{base_url.rstrip('/')}/downloads/{public_name}"

    ssh = paramiko.SSHClient()
    ssh.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    ssh.connect(hostname=host, username=user, password=password, timeout=20)
    try:
        _run_remote(
            ssh,
            f"mkdir -p {shlex.quote(upload_dir)} {shlex.quote(public_dir)}",
        )

        sftp = ssh.open_sftp()
        try:
            sftp.put(local_file, remote_upload_path)
        finally:
            sftp.close()

        _, out, _ = _run_remote(
            ssh,
            " && ".join(
                [
                    f"cp -f {shlex.quote(remote_upload_path)} {shlex.quote(remote_public_path)}",
                    f"stat -c '%s' {shlex.quote(remote_upload_path)}",
                    f"sha256sum {shlex.quote(remote_upload_path)}",
                ]
            ),
        )
        lines = [line.strip() for line in out.splitlines() if line.strip()]
        if len(lines) < 2:
            _fail("Failed to read remote file stats/hash after upload.")
        size = int(lines[-2])
        sha256 = lines[-1].split()[0].strip()

        payload = {
            "platform": platform,
            "version": version,
            "build_number": build,
            "min_supported_version": min_ver,
            "min_supported_build": min_build,
            "force_update": 1 if force_update else 0,
            "download_url": download_url,
            "release_notes": release_notes.strip(),
            "file_path": file_path_rel,
            "file_size": size,
            "file_sha256": sha256,
        }
        payload_b64 = base64.b64encode(
            json.dumps(payload, ensure_ascii=False).encode("utf-8")
        ).decode("ascii")

        php_code = (
            f"require {json.dumps(posixpath.join(remote_root, 'includes', 'db.php'))};"
            f"require {json.dumps(posixpath.join(remote_root, 'includes', 'mobile_app_updates.php'))};"
            "$payload=json_decode(base64_decode(getenv('PAYLOAD_BASE64')), true);"
            "$release=mobile_updates_create_release($payload, 0);"
            "echo json_encode($release, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);"
        )
        cmd = (
            "PAYLOAD_BASE64="
            + shlex.quote(payload_b64)
            + " php -r "
            + shlex.quote(php_code)
        )
        _, release_json, _ = _run_remote(ssh, cmd)
        release_json = release_json.strip()
        if not release_json:
            _fail("Release creation returned empty response.")

        return PublishResult(
            platform=platform,
            version=version,
            build=build,
            remote_upload_path=remote_upload_path,
            remote_public_path=remote_public_path,
            download_url=download_url,
            sha256=sha256,
            size=size,
            release_json=release_json,
        )
    finally:
        ssh.close()


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="Publish app release to server")
    parser.add_argument("--host", required=True, help="SSH host")
    parser.add_argument("--user", required=True, help="SSH username")
    parser.add_argument("--password", required=True, help="SSH password")
    parser.add_argument("--platform", required=True, choices=sorted(ALLOWED_PLATFORMS))
    parser.add_argument("--version", required=True, help="App version (e.g. 1.1.2)")
    parser.add_argument("--build", type=int, required=True, help="Build number")
    parser.add_argument("--file", required=True, help="Local artifact path")
    parser.add_argument("--base-url", default=DEFAULT_BASE_URL, help="Public base URL")
    parser.add_argument("--remote-root", default=DEFAULT_REMOTE_ROOT, help="Remote web root")
    parser.add_argument("--force-update", action="store_true", help="Enable force update")
    parser.add_argument("--min-supported-version", default="", help="Min supported version")
    parser.add_argument("--min-supported-build", type=int, default=0, help="Min supported build")
    parser.add_argument("--release-notes", default="", help="Release notes")
    return parser.parse_args()


def main() -> None:
    args = parse_args()
    result = publish_release(
        host=args.host,
        user=args.user,
        password=args.password,
        platform=args.platform,
        version=args.version,
        build=args.build,
        local_file=args.file,
        base_url=args.base_url,
        remote_root=args.remote_root,
        force_update=args.force_update,
        min_supported_version=args.min_supported_version.strip() or None,
        min_supported_build=args.min_supported_build if args.min_supported_build > 0 else None,
        release_notes=args.release_notes.strip()
        or f"{args.platform.capitalize()} release {args.version}+{args.build}",
    )

    print("[OK] Published release")
    print(f"  platform: {result.platform}")
    print(f"  version:  {result.version}+{result.build}")
    print(f"  upload:   {result.remote_upload_path}")
    print(f"  public:   {result.remote_public_path}")
    print(f"  url:      {result.download_url}")
    print(f"  size:     {result.size}")
    print(f"  sha256:   {result.sha256}")
    print(f"  release:  {result.release_json}")


if __name__ == "__main__":
    main()
