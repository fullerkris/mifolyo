"""Diagnostic only: compare overlapping, unprivileged Docker Desktop clocks."""
import argparse
from contextlib import contextmanager
import os
from pathlib import Path
import re
import secrets
import select
import subprocess
import sys
import tempfile
import time

from contracts import Invalid, canonical, decode, digest, exact, integer, require, sha
from linux_observation import LinuxReader
from streams import Deadline


DOCKER = ("docker", "--context", "desktop-linux")
FIELDS = ("kernel_boot_sha256", "ns_device", "time_ns", "time_offsets_sha256", "resolution_ns")


def sample(reader, topology=False):
    # The policy read can fail on LinuxKit. Do not construct a kernel context
    # from this subset, or infer a shared clock from two zero offset files.
    boot = reader.read("/proc/sys/kernel/random/boot_id", 64)
    require(re.fullmatch(rb"[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\n", boot), "BOOT_ID")
    namespaces, device = reader.namespaces()
    offsets = reader.read("/proc/self/timens_offsets", 256)
    require(re.fullmatch(rb"\s*monotonic\s+0\s+0\s+boottime\s+0\s+0\s*", offsets), "CLOCK_OFFSETS")
    result = {"kernel_boot_sha256": sha(boot), "ns_device": device, "time_ns": namespaces["time_ns"],
        "time_offsets_sha256": sha(offsets), "resolution_ns": round(time.clock_getres(time.CLOCK_MONOTONIC) * 10**9)}
    if topology:
        result["pid_ns"] = namespaces["pid_ns"]
    return result


def worker(topology, joined):
    reader = LinuxReader.native_process()
    require(reader.architecture == "aarch64" and os.getuid() == os.getgid() == 999, "CLOCK_PLATFORM")
    require((os.getpid() > 1) == joined, "CLOCK_PID")
    before = sample(reader, topology)
    sys.stdout.buffer.write(canonical(before))
    sys.stdout.buffer.flush()
    require(select.select([sys.stdin], [], [], 25)[0], "CLOCK_TIMEOUT")
    require(sys.stdin.buffer.read(1) == b"+" and before == sample(reader, topology), "CLOCK_CHANGED")


def receive(stream, deadline, topology=False):
    raw = b""
    while not raw.endswith(b"\n"):
        require(select.select([stream], [], [], deadline.remaining())[0], "CLOCK_TIMEOUT")
        chunk = os.read(stream.fileno(), 513 - len(raw))
        require(chunk and len(raw) + len(chunk) <= 512, "CLOCK_FRAME")
        raw += chunk
    values = decode(raw, 512)
    exact(values, (*FIELDS, "pid_ns") if topology else FIELDS)
    if topology:
        integer(values["pid_ns"], 1)
    for key in ("kernel_boot_sha256", "time_offsets_sha256"):
        digest(values[key])
    for key in ("ns_device", "time_ns"):
        integer(values[key], 1)
    integer(values["resolution_ns"], 1, 1000000)
    return values


@contextmanager
def peer(image, label, deadline, *, topology=False, cidfile=None, join=None):
    options = []
    if cidfile is not None:
        options.extend(["--cidfile", str(cidfile)])
    if join is not None:
        # Only join the newly launched probe, never a user-supplied name or ID.
        require(topology and re.fullmatch(r"[0-9a-f]{64}", join), "CLOCK_PEER")
        owned = subprocess.check_output([*DOCKER, "ps", "--no-trunc", "-q", "--filter", "label=" + label],
            timeout=deadline.remaining(), stderr=subprocess.DEVNULL)
        require(owned == join.encode() + b"\n", "CLOCK_PEER")
        options.append("--pid=container:" + join)
    args = [*DOCKER, "run", "--rm", "--pull=never", "--platform", "linux/arm64",
        "--label", label, "--network=none", "--read-only", "--user=999:999",
        "--cap-drop=ALL", "--security-opt=no-new-privileges", "--ulimit=core=0:0",
        "--cpus=1", "--pids-limit=16", "--memory=64m", "--memory-swap=64m",
        *options, "--entrypoint=python3", "-i", image, "-E", "-s", "-B", "/probe/desktop_clock.py",
        "--sample-joined" if join else "--sample"]
    if topology:
        args.append("--topology")
    with subprocess.Popen(args, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as proc:
        try:
            yield receive(proc.stdout, deadline, topology)
            proc.stdin.write(b"+")
            proc.stdin.close()
            require(proc.wait(timeout=deadline.remaining()) == 0 and not proc.stdout.read(1), "CLOCK_UNSTABLE")
        finally:
            if proc.poll() is None:
                proc.kill()


def differences(first, second):
    return [key for key in FIELDS if first[key] != second[key]]


def compare_topology(image, label, deadline):
    # Keep all three probes alive for the comparison. The outer probe must
    # outlive the process that shares its PID namespace.
    with tempfile.TemporaryDirectory() as tmp:
        cid = Path(tmp) / "first.cid"
        with peer(image, label, deadline, topology=True, cidfile=cid) as first:
            with cid.open("rb") as stream:
                raw = stream.read(66)
            require(re.fullmatch(rb"[0-9a-f]{64}\n?", raw), "CLOCK_PEER")
            with peer(image, label, deadline, topology=True, join=raw[:64].decode()) as joined:
                with peer(image, label, deadline, topology=True) as other:
                    # Namespace inode numbers alone are not comparable across
                    # kernel boots or namespace filesystems.
                    for key in ("kernel_boot_sha256", "ns_device"):
                        require(first[key] == joined[key] == other[key], "CLOCK_DOMAIN")
                    require(first["pid_ns"] == joined["pid_ns"] != other["pid_ns"], "CLOCK_LAYOUT")
                    return {"private1_joined": differences(first, joined),
                        "private1_private2": differences(first, other), "joined_private2": differences(joined, other)}


def compare(image, *, topology=False):
    require(re.fullmatch(r"sha256:[0-9a-f]{64}", image), "CLOCK_IMAGE")
    label = "org.mifolyo.clock-check=" + secrets.token_hex(16)
    report = {"kind": "desktop_clock_diagnostic", "image": image, "status": "UNAVAILABLE",
        "differing_fields": None, "probes_removed": False, "host_admitted": False,
        "execution_authorized": False, "runtime_evidence": False, "native_trials_run": 0}
    deadline = Deadline(20)
    if topology:
        report.update(pid_layout_verified=False, pair_differences=None)
    try:
        if topology:
            pairs = compare_topology(image, label, deadline)
            changed = [key for key in FIELDS if any(key in fields for fields in pairs.values())]
        else:
            with peer(image, label, deadline) as first:
                with peer(image, label, deadline) as second:
                    changed = differences(first, second)
        deadline.check()
        if topology:
            report.update(pid_layout_verified=True, pair_differences=pairs)
        report.update(differing_fields=changed, status="MISMATCH" if changed else "MATCH")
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
    mode.add_argument("--sample-joined", action="store_true", help=argparse.SUPPRESS)
    parser.add_argument("--topology", action="store_true", help="compare two private probes and a third sharing the first PID namespace")
    args = parser.parse_args()
    if args.sample or args.sample_joined:
        require(not args.sample_joined or args.topology, "CLOCK_LAYOUT")
        worker(args.topology, args.sample_joined)
        return 0
    result = compare(args.image, topology=args.topology)
    sys.stdout.buffer.write(canonical(result))
    return 0 if result["status"] == "MATCH" else 1


if __name__ == "__main__":
    raise SystemExit(main())
