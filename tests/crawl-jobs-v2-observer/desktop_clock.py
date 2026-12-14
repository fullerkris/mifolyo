"""Diagnostic only: compare two overlapping, unprivileged Docker Desktop clocks."""
import argparse
from contextlib import contextmanager
import os
import re
import secrets
import select
import subprocess
import sys
import time

from contracts import Invalid, canonical, decode, digest, exact, integer, require, sha
from linux_observation import LinuxReader
from streams import Deadline


DOCKER = ("docker", "--context", "desktop-linux")
FIELDS = ("kernel_boot_sha256", "ns_device", "time_ns", "time_offsets_sha256", "resolution_ns")


def sample(reader):
    # The policy read can fail on LinuxKit. Do not construct a kernel context
    # from this subset, or infer a shared clock from two zero offset files.
    boot = reader.read("/proc/sys/kernel/random/boot_id", 64)
    require(re.fullmatch(rb"[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\n", boot), "BOOT_ID")
    namespaces, device = reader.namespaces()
    offsets = reader.read("/proc/self/timens_offsets", 256)
    require(re.fullmatch(rb"\s*monotonic\s+0\s+0\s+boottime\s+0\s+0\s*", offsets), "CLOCK_OFFSETS")
    return {"kernel_boot_sha256": sha(boot), "ns_device": device, "time_ns": namespaces["time_ns"],
        "time_offsets_sha256": sha(offsets), "resolution_ns": round(time.clock_getres(time.CLOCK_MONOTONIC) * 10**9)}


def worker():
    reader = LinuxReader.native_process()
    require(reader.architecture == "aarch64" and os.getpid() == 1 and os.getuid() == 999, "CLOCK_PLATFORM")
    before = sample(reader)
    sys.stdout.buffer.write(canonical(before))
    sys.stdout.buffer.flush()
    require(select.select([sys.stdin], [], [], 25)[0], "CLOCK_TIMEOUT")
    require(sys.stdin.buffer.read(1) == b"+" and before == sample(reader), "CLOCK_CHANGED")


def receive(stream, deadline):
    raw = b""
    while not raw.endswith(b"\n"):
        require(select.select([stream], [], [], deadline.remaining())[0], "CLOCK_TIMEOUT")
        chunk = os.read(stream.fileno(), 513 - len(raw))
        require(chunk and len(raw) + len(chunk) <= 512, "CLOCK_FRAME")
        raw += chunk
    values = decode(raw, 512)
    exact(values, FIELDS)
    for key in ("kernel_boot_sha256", "time_offsets_sha256"):
        digest(values[key])
    for key in ("ns_device", "time_ns"):
        integer(values[key], 1)
    integer(values["resolution_ns"], 1, 1000000)
    return values


@contextmanager
def peer(image, label, deadline):
    args = [*DOCKER, "run", "--rm", "--pull=never", "--platform", "linux/arm64",
        "--label", label, "--network=none", "--read-only", "--user=999:999",
        "--cap-drop=ALL", "--security-opt=no-new-privileges", "--ulimit=core=0:0",
        "--cpus=1", "--pids-limit=16", "--memory=64m", "--memory-swap=64m",
        "--entrypoint=python3", "-i", image, "-E", "-s", "-B", "/probe/desktop_clock.py", "--sample"]
    with subprocess.Popen(args, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as proc:
        try:
            yield receive(proc.stdout, deadline)
            proc.stdin.write(b"+")
            proc.stdin.close()
            require(proc.wait(timeout=deadline.remaining()) == 0 and not proc.stdout.read(1), "CLOCK_UNSTABLE")
        finally:
            if proc.poll() is None:
                proc.kill()


def compare(image):
    require(re.fullmatch(r"sha256:[0-9a-f]{64}", image), "CLOCK_IMAGE")
    label = "org.mifolyo.clock-check=" + secrets.token_hex(16)
    report = {"kind": "desktop_clock_diagnostic", "image": image, "status": "UNAVAILABLE",
        "differing_fields": None, "probes_removed": False, "host_admitted": False,
        "execution_authorized": False, "runtime_evidence": False, "native_trials_run": 0}
    deadline = Deadline(20)
    try:
        # Both peers must be alive before either is released. The outer
        # peer must still verify its initial observation after the inner exits.
        with peer(image, label, deadline) as first:
            with peer(image, label, deadline) as second:
                differences = [key for key in FIELDS if first[key] != second[key]]
        deadline.check()
        report.update(differing_fields=differences, status="MISMATCH" if differences else "MATCH")
    except (OSError, Invalid, subprocess.SubprocessError):
        pass
    try:
        remaining = subprocess.check_output([*DOCKER, "ps", "-aq", "--filter", "label=" + label],
            timeout=5, stderr=subprocess.DEVNULL)
        report["probes_removed"] = remaining == b""
    except (OSError, subprocess.SubprocessError):
        pass
    if not report["probes_removed"]:
        report["status"] = "CLEANUP_UNCONFIRMED"
        report["probe_label"] = label
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--image", help="full local ARM64 preflight image ID, including sha256:")
    mode.add_argument("--sample", action="store_true", help=argparse.SUPPRESS)
    args = parser.parse_args()
    if args.sample:
        worker()
        return 0
    result = compare(args.image)
    sys.stdout.buffer.write(canonical(result))
    return 0 if result["status"] == "MATCH" else 1


if __name__ == "__main__":
    raise SystemExit(main())
