"""Diagnostic only: check task-event prerequisites inside one unprivileged probe."""
import argparse
import ctypes
import errno
import os
import re
import struct
import sys

from contracts import Invalid, canonical, elf_architecture, integer, require, sha
from host_preflight import decompress_config, read_config
from linux_observation import LinuxReader


def build_options(raw):
    data = decompress_config(raw)
    lines = data.splitlines()
    options = {}
    for name in ("CONNECTOR", "PROC_EVENTS", "TASKSTATS", "PERF_EVENTS", "EVENT_TRACING"):
        key = b"CONFIG_" + name.encode()
        found = [line for line in lines if line.startswith((key + b"=", b"# " + key + b" "))]
        states = {key + b"=y": "BUILT_IN", key + b"=m": "MODULE", b"# " + key + b" is not set": "DISABLED"}
        require(not found or (len(found) == 1 and found[0] in states), "KCONFIG_OPTION")
        options[name] = states[found[0]] if found else "UNREPORTED"
    return {"config_sha256": sha(data), "options": options}


def _observe(action):
    try:
        return action()
    except FileNotFoundError:
        return "MISSING"
    except PermissionError:
        return "DENIED"
    except (OSError, Invalid):
        return "UNAVAILABLE"


def _trace_id(reader, event):
    value = reader.read("/sys/kernel/tracing/events/sched/sched_process_" + event + "/id", 16)
    require(re.fullmatch(rb"[1-9][0-9]{0,9}\n", value) and int(value) <= 0xffffffff, "TRACE_ID")
    return "READABLE"


def _paranoid(reader):
    value = reader.read("/proc/sys/kernel/perf_event_paranoid", 16)
    require(re.fullmatch(rb"(?:0|-?[1-9][0-9]{0,9})\n", value), "PERF_POLICY")
    return integer(int(value), -(2**31), 2**31 - 1)


def _self_event(architecture):
    """One disabled PERF_COUNT_SW_DUMMY, for the calling thread only. No ring or reads."""
    # Linux UAPI perf_event_attr, VER0 (64 bytes). Request task lifecycle
    # records and inheritance, exclude kernel/hypervisor and never enable.
    numbers = {"aarch64": 241, "x86_64": 298}
    require(architecture in numbers and sys.byteorder == "little" and ctypes.sizeof(ctypes.c_long) == 8,
        "PERF_ABI")
    attr = ctypes.create_string_buffer(64)
    flags = (1 << 0) | (1 << 1) | (1 << 5) | (1 << 6) | (1 << 13)
    struct.pack_into("<IIQQQQQ", attr, 0, 1, 64, 9, 0, 0, 0, flags)
    syscall = ctypes.CDLL(None, use_errno=True).syscall
    syscall.restype = ctypes.c_long
    syscall.argtypes = [ctypes.c_long, ctypes.c_void_p, ctypes.c_int, ctypes.c_int, ctypes.c_int, ctypes.c_ulong]
    # pid=0, cpu=-1, group_fd=-1, PERF_FLAG_FD_CLOEXEC. No supplied PID or CPU.
    fd = syscall(numbers[architecture], ctypes.byref(attr), 0, -1, -1, 8)
    if fd < 0:
        return {errno.EACCES: "EACCES", errno.EPERM: "EPERM", errno.ENOSYS: "ENOSYS",
            errno.EOPNOTSUPP: "EOPNOTSUPP"}.get(ctypes.get_errno(), "UNAVAILABLE")
    os.close(fd)
    return "OPENED_DISABLED"


def inspect_sources():
    result = {"version": 1, "kind": "c0_task_source_diagnostic", "status": "UNAVAILABLE",
        "observations": None, "independent_events_verified": False, "host_admitted": False,
        "execution_authorized": False, "runtime_evidence": False, "native_trials_run": 0}
    try:
        reader = LinuxReader.native_process()
        require(os.getpid() == 1, "PROBE_PID")
        with open("/proc/self/exe", "rb") as exe:
            require(elf_architecture(exe.read(64)) == reader.architecture, "PROBE_ABI")
        before = reader.security()
        observed = {"architecture": reader.architecture, "kernel_release_sha256": sha(os.uname().release.encode()),
            "build": _observe(lambda: build_options(read_config())),
            "fork_id": _observe(lambda: _trace_id(reader, "fork")),
            "exit_id": _observe(lambda: _trace_id(reader, "exit")),
            "perf_event_paranoid": _observe(lambda: _paranoid(reader)),
            "perf_self": _self_event(reader.architecture)}
        require(reader.security() == before, "PROBE_CHANGED")
        result.update(status="DIAGNOSTIC_ONLY", observations=observed)
    except (Invalid, OSError, AttributeError):
        pass
    require(len(canonical(result)) <= 1024, "DIAGNOSTIC_SIZE")
    return result


def main():
    argparse.ArgumentParser(description=__doc__).parse_args()
    result = inspect_sources()
    sys.stdout.buffer.write(canonical(result))
    return 0 if result["status"] == "DIAGNOSTIC_ONLY" else 1


if __name__ == "__main__":
    raise SystemExit(main())
