"""Local-only closed Docker adapter; mutations require an outer authorizer.

There is no run CLI or approval issuer here. Construction and metadata reads do
not authorize mutation. Runtime admission and oracle observations remain distinct
from a complete accepted experiment or execution approval.
"""
import json
import os
from pathlib import Path
import selectors
import stat
import subprocess
import tempfile
import time

from contracts import LIMITS, Invalid, canonical, digest, exact, integer, require, runtime_architecture, sha, validate_preparation
from owned_resources import ACTORS, VOLUMES, TMPFS_OPTIONS, Registry, admit_container, admit_volume, container_spec, container_identity, disabled_healthcheck, empty_optional, hex_id, labels, name, validate_scope, validate_snapshot, volume_spec
from profiles import profile
from streams import ProcessStream
import runtime_admission
from runtime_context import ContextLease, ContextSource
from owned_resources import timestamp
from engine_metadata import read_engine_metadata
from host_preflight import INFO_FIELDS, VERSION_FIELDS, metadata
from local_process import kill_and_reap, wait_unreaped

MAX_COMMAND_BYTES = 262144
DOCKER = "/usr/bin/docker"
PREFIX = [DOCKER, "--host", "unix:///var/run/docker.sock"]


def clean_environment(directory):
    # An allowlist also excludes dynamic-loader injection, proxies, API/context
    # overrides, credentials, telemetry endpoints and future ambient variables.
    return {"PATH": "/usr/bin:/bin", "LC_ALL": "C", "HOME": directory, "DOCKER_CONFIG": directory,
        "DOCKER_CLI_HINTS": "false", "DOCKER_CLI_HOOKS": "false", "OTEL_SDK_DISABLED": "true"}


def cli_arguments(argv, *, actor=False):
    require(type(argv) is list and 4 <= len(argv) <= 256 and
        all(type(item) is str and item and "\x00" not in item and len(item) <= 4096 for item in argv) and
        sum(map(len, argv)) <= 32768 and argv[:3] == PREFIX, "DOCKER_ARGV")
    args = argv[3:]
    forbidden = {"--help", "-h", "help", "__complete", "__completeNoDesc", "--config", "--context", "-c", "--host", "-H"}
    require(not any(item.split("=", 1)[0] in forbidden for item in args), "DOCKER_ARGV")
    # Docker's parser accepts clustered/attached short options (-hh, -Dh, -H...).
    # Our generated CLI options are all long. Only the oracle's fixed positional
    # interpreter tail uses short options, after its entrypoint and image ID.
    flag_args = args
    if (not actor and args[:2] == ["container", "create"] and len(args) >= 8 and
            args[-6:-4] == ["--entrypoint", "python3"] and args[-3:] == ["-I", "-B", "/oracle/worker.py"]):
        require(args[-4].startswith("sha256:"), "DOCKER_ARGV")
        digest(args[-4][7:])
        flag_args = args[:-3]
    require(not any(item.startswith("-") and not item.startswith("--") for item in flag_args), "DOCKER_ARGV")
    if actor:
        require(len(args) == 5 and args[:4] == ["container", "start", "--attach", "--interactive"], "DOCKER_ARGV")
        hex_id(args[-1])
    else:
        require(len(args) >= 3 and tuple(args[:2]) in {
            ("container", "inspect"), ("container", "create"), ("container", "ls"),
            ("container", "kill"), ("container", "wait"), ("container", "rm"),
            ("volume", "inspect"), ("volume", "create"), ("volume", "rm"), ("image", "inspect")}, "DOCKER_ARGV")


def verify_cli():
    # Fixed native binary in an administrator-controlled directory; never PATH,
    # a shell wrapper, a symlink, or a writable/special executable.
    for path in ("/", "/usr", "/usr/bin"):
        info = os.lstat(path)
        require(stat.S_ISDIR(info.st_mode) and info.st_uid == 0 and not info.st_mode & 0o022, "DOCKER_BINARY")
    fd = os.open(DOCKER, os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as stream:
        info = os.fstat(stream.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_uid == 0 and not info.st_mode & 0o6022 and
            info.st_mode & 0o111 and stream.read(4) == b"\x7fELF", "DOCKER_BINARY")


def trial_admission(snapshot, preparation, context, frames):
    """Reconstruct all peer bindings from the owned inventory, never from a receipt."""
    saved = validate_snapshot(snapshot)
    scope = saved["scope"]
    require(saved["generation"] == 10 and not scope["case_id"].startswith("N."), "TRIAL_INVENTORY")
    validate_preparation(preparation)
    context = runtime_admission.validate_context(context)
    require(context["yama_scope"] == 0, "C0_SIBLING_POLICY")
    exact(frames, ACTORS)
    peers, namespaces = {}, {}
    for role in ACTORS:
        require(preparation["artifacts"][role + "_profile"] == scope["profiles"][role], "NATIVE_ADMISSION_PROFILE")
        binding = {"architecture": scope["architecture"], "case_id": scope["case_id"],
            "invocation_sha256": sha(canonical(scope)), "role": role, "image": scope["images"][role],
            "container_id": saved["entries"][role]["reference"]["id"]}
        peer = runtime_admission.validate(frames[role], binding, preparation, context, target=peers.get("target"))
        identity = runtime_admission.native_frame(peer["frames"][0], "IDENTITY")
        # Individual admission checks each peer against the target. The oracle
        # and observer must also be isolated from one another.
        for key in ("mnt_ns", "ipc_ns", "net_ns", "cgroup_ns"):
            used = namespaces.setdefault(key, set())
            require(identity[key] not in used, "TRIAL_PRIVATE_NAMESPACE")
            used.add(identity[key])
        peers[role] = peer
    return {role: runtime_admission.summary(peer) for role, peer in peers.items()}


class DockerProcessStream(ProcessStream):
    """Keep the empty private CLI config alive until transport cleanup finishes."""
    def __init__(self, argv, binding, budget, deadline, **kwargs):
        deadline.check()
        cli_arguments(argv, actor=True)
        verify_cli()
        # Explicit /tmp ignores TMPDIR/TEMP and gets a fresh mode-0700 directory.
        self._configuration = tempfile.TemporaryDirectory(prefix="obs1-docker-", dir="/tmp")
        try:
            deadline.check()
            super().__init__([*argv[:3], "--config", self._configuration.name, *argv[3:]],
                binding, budget, deadline, env=clean_environment(self._configuration.name), cwd="/", **kwargs)
        except BaseException:
            self._configuration.cleanup()
            raise

    def close(self):
        try:
            super().close()
        finally:
            self._configuration.cleanup()


def command(argv, deadline):
    """Plugin-free metadata; isolated, closed builtin CLI lifecycle operations."""
    deadline.check()
    if argv == [*PREFIX, "info", "--format", "{{.ID}}"]:
        value = metadata(read_engine_metadata("info", deadline), INFO_FIELDS, engine_response=True)["id"]
        require(type(value) is str and 0 < len(value) <= 256, "DAEMON_IDENTITY")
        deadline.check()
        return 0, value.encode(), b""
    if argv == [*PREFIX, "version", "--format", "{{json .Server}}"]:
        value = metadata(read_engine_metadata("version", deadline), VERSION_FIELDS, engine_response=True)
        deadline.check()
        return 0, canonical({field: value[key] for key, field in VERSION_FIELDS.items()}), b""
    cli_arguments(argv)
    verify_cli()
    with tempfile.TemporaryDirectory(prefix="obs1-docker-", dir="/tmp") as directory:
        return bounded_command([*argv[:3], "--config", directory, *argv[3:]], deadline, clean_environment(directory))


def bounded_command(argv, deadline, env):
    """Drain both pipes; kill the owned group on every path before reaping."""
    deadline.check()
    output = {"out": bytearray(), "err": bytearray()}
    mux = selectors.DefaultSelector()
    process = None
    try:
        deadline.check()
        process = subprocess.Popen(argv, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
            env=env, cwd="/", start_new_session=True, close_fds=True)
        for stream, key in ((process.stdout, "out"), (process.stderr, "err")):
            os.set_blocking(stream.fileno(), False)
            mux.register(stream, selectors.EVENT_READ, key)
        while mux.get_map():
            for event, _ in mux.select(min(deadline.remaining(), 0.05)):
                deadline.check()
                try:
                    chunk = os.read(event.fd, 4096)
                except (BlockingIOError, InterruptedError):
                    continue
                if not chunk:
                    mux.unregister(event.fileobj)
                    continue
                require(sum(map(len, output.values())) + len(chunk) <= MAX_COMMAND_BYTES, "COMMAND_OUTPUT_BOUND")
                output[event.data].extend(chunk)
        wait_unreaped(process, deadline)
    finally:
        try:
            if process is not None:
                kill_and_reap(process)
        finally:
            mux.close()
            if process is not None:
                process.stdout.close()
                process.stderr.close()
    deadline.check()
    return process.returncode, bytes(output["out"]), bytes(output["err"])


class DockerBackend:
    evidence_kind = "docker_metadata_only"

    def __init__(self, value, profile_files, *, authorize=None, runner=command, stream_factory=DockerProcessStream):
        self.scope = validate_scope(value)
        self.scope_sha256 = sha(canonical(self.scope))
        exact(profile_files, ACTORS)
        self.profile_files = {role: Path(path) for role, path in profile_files.items()}
        self.authorize, self.runner, self.stream_factory = authorize, runner, stream_factory
        self.evidence_kind = "docker_metadata_only" if runner is command and stream_factory is DockerProcessStream else "simulated"
        self.prefix = list(PREFIX)
        self._actor_streams, self._native_admissions = {}, {}
        self._runtime_starts = {}
        self._context_lease, self._oracle_session = None, None
        self._provisioned = None

    def acquire_runtime_context(self, source, preparation, budget, deadline):
        require(isinstance(source, ContextSource) and not self._actor_streams, "CONTEXT_BEFORE_ACTORS")
        self._context_lease, self._provisioned = None, None
        validate_preparation(preparation)
        require(preparation["architecture"] == self.scope["architecture"] == source.anchor["architecture"], "CONTEXT_ARCHITECTURE")
        self._authorize("runtime_context")
        self.verify_platform(deadline)
        lease = source.acquire(self.scope["case_id"], self.scope_sha256, preparation, self.scope["daemon_sha256"], deadline, budget)
        self._daemon(deadline)
        self._authorize("runtime_context")
        lease.check(deadline)
        self._context_lease = lease
        return lease

    def acquire_provisioned_context(self, bundle, preparation, budget, deadline, *, authorize_source=None):
        from context_transport import provisioned_source
        require(not self._actor_streams, "CONTEXT_BEFORE_ACTORS")
        self._context_lease, self._provisioned = None, None
        validate_preparation(preparation)
        require(preparation["architecture"] == self.scope["architecture"], "CONTEXT_ARCHITECTURE")
        self._authorize("runtime_context")
        source = provisioned_source(bundle, preparation, authorize=authorize_source)
        lease = self.acquire_runtime_context(source, preparation, budget, deadline)
        observed = lease.view(self.scope["case_id"], self.scope_sha256, preparation, deadline)
        require(observed["yama_scope"] == 0, "C0_SIBLING_POLICY")
        lease.receipt["provisioning"] = dict(source.provisioning_receipt)
        # The public receipt is diagnostic, never a substitute for this exact
        # authenticated exchange, its expiry or the budget it already charged.
        self._provisioned = (lease, budget, lease.clock, lease.end, self.runner, self.stream_factory,
            sha(canonical(lease.binding)), sha(canonical(observed)))
        return lease

    def _activation_context(self, budget, deadline):
        # Only fully simulated backends can exercise actor fixtures without
        # an installed source. Mixing a fake runner with live CLI streams
        # must not turn off the deployment requirement.
        if self._provisioned is None and self.evidence_kind == "simulated" and self.runner is not command and self.stream_factory is not DockerProcessStream:
            return
        require(self._provisioned is not None, "PROVISIONED_CONTEXT_REQUIRED")
        lease, shared, clock, end, runner, factory, binding, context = self._provisioned
        require(self.runner is runner and self.stream_factory is factory and
            (runner is command) == (factory is DockerProcessStream) and
            lease is self._context_lease and budget is shared and lease.clock is clock and lease.end == end and
            sha(canonical(self.scope)) == self.scope_sha256 and sha(canonical(lease.binding)) == binding and
            sha(canonical(lease._context)) == context, "PROVISIONED_CONTEXT_CHANGED")
        lease.check(deadline)

    def _authorize(self, action):
        require(callable(self.authorize) and self.authorize(action, self.scope_sha256) is True, "EXECUTION_NOT_APPROVED")

    def _daemon(self, deadline):
        raw = self._success(["info", "--format", "{{.ID}}"], deadline).strip()
        require(0 < len(raw) <= 256 and sha(raw) == self.scope["daemon_sha256"], "DAEMON_IDENTITY")

    def _call(self, args, deadline):
        deadline.check()
        try:
            code, out, err = self.runner([*self.prefix, *args], deadline)
        except Exception:
            raise Invalid("DOCKER_TRANSPORT") from None
        require(type(code) is int and type(out) is bytes and type(err) is bytes and len(out) + len(err) <= MAX_COMMAND_BYTES, "DOCKER_OUTPUT")
        return code, out, err

    def _success(self, args, deadline):
        code, out, _ = self._call(args, deadline)
        require(code == 0, "DOCKER_FAILED")
        return out

    def _selector(self, kind, selector):
        require(kind in ("container", "volume", "image") and type(selector) is str, "DOCKER_SELECTOR")
        if kind == "image":
            require(selector in self.scope["images"].values(), "IMAGE_SELECTOR")
        elif kind == "volume":
            require(selector in {name(self.scope, role) for role in VOLUMES}, "VOLUME_SELECTOR")
        elif selector not in {name(self.scope, role) for role in ACTORS}:
            hex_id(selector)

    def inspect(self, kind, selector, deadline):
        self._selector(kind, selector)
        self._daemon(deadline)
        code, out, err = self._call([kind, "inspect", selector], deadline)
        self._daemon(deadline)
        if code:
            missing = {f"Error: No such {kind}: {selector}", f"Error response from daemon: No such {kind}: {selector}",
                f"Error: No such object: {selector}", f"Error response from daemon: No such object: {selector}"}
            if kind == "volume":
                missing.add(f"Error response from daemon: get {selector}: no such volume")
            if code == 1 and out.strip() in (b"", b"[]") and err.strip() in {value.encode() for value in missing}:
                return None
            raise Invalid("INSPECTION_FAILED")
        try:
            values = json.loads(out)
            require(type(values) is list and len(values) == 1 and type(values[0]) is dict, "INSPECTION_SHAPE")
            return values[0]
        except (ValueError, UnicodeError, RecursionError):
            raise Invalid("INSPECTION_SHAPE") from None

    def verify_platform(self, deadline):
        selected = runtime_architecture(self.scope["architecture"])
        self._daemon(deadline)
        raw = self._success(["version", "--format", "{{json .Server}}"], deadline)
        try:
            value = json.loads(raw)
        except (ValueError, UnicodeError, RecursionError):
            raise Invalid("PLATFORM") from None
        require(type(value) is dict and value.get("Os") == selected["os"] and value.get("Arch") == selected["image_architecture"], "PLATFORM")
        return {"os": selected["os"], "architecture": selected["image_architecture"],
            "platform_sha256": self.scope["platform_sha256"], "metadata_sha256": sha(canonical(value)), "runtime_feasibility_proven": False}

    def attachments(self, volume, deadline):
        self._selector("volume", volume)
        self._daemon(deadline)
        raw = self._success(["container", "ls", "--all", "--no-trunc", "--filter", "volume=" + volume, "--format", "{{.ID}}"], deadline)
        self._daemon(deadline)
        try:
            ids = raw.decode("ascii").splitlines()
        except UnicodeError:
            raise Invalid("ATTACHMENTS") from None
        require(len(ids) <= 64 and len(ids) == len(set(ids)), "ATTACHMENTS")
        for value in ids:
            hex_id(value)
        return sorted(ids)

    def _profile_file(self, role):
        path = self.profile_files[role]
        require(path.is_absolute(), "PROFILE_FILE")
        try:
            fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
            with os.fdopen(fd, "rb") as stream:
                info = os.fstat(stream.fileno())
                require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and 0 < info.st_size <= 32768, "PROFILE_FILE")
                raw = stream.read(32769)
        except OSError:
            raise Invalid("PROFILE_FILE") from None
        require(raw == canonical(profile(role, self.scope["architecture"])) and sha(raw) == self.scope["profiles"][role], "PROFILE_FILE_CONTENT")
        return str(path)

    def _admit_image(self, expected, deadline):
        image = self.inspect("image", expected["image"], deadline)
        selected = runtime_architecture(expected["architecture"])
        require(type(image) is dict and image.get("Id") == expected["image"] and image.get("Os") == selected["os"] and
            image.get("Architecture") == selected["image_architecture"], "IMAGE_IDENTITY")
        cfg = image.get("Config")
        require(type(cfg) is dict and empty_optional(cfg.get("OnBuild"), list) and empty_optional(cfg.get("Volumes"), dict), "IMAGE_DEFAULTS")
        disabled_healthcheck(cfg.get("Healthcheck"))
        env = [] if cfg.get("Env") is None else cfg["Env"]
        require(type(env) is list and sha(canonical(env)) == expected["environment_sha256"], "IMAGE_ENVIRONMENT")

    def create_volume(self, expected, deadline):
        require(canonical(expected) == canonical(volume_spec(self.scope, expected.get("role"))), "VOLUME_SPEC")
        self._authorize("create_volume")
        self._daemon(deadline)
        args = ["volume", "create", "--driver", "local"]
        for key, value in sorted(TMPFS_OPTIONS.items()):
            args += ["--opt", key + "=" + value]
        for key, value in sorted(expected["labels"].items()):
            args += ["--label", key + "=" + value]
        self._authorize("create_volume")
        raw = self._success([*args, expected["name"]], deadline)
        require(raw.strip() == expected["name"].encode(), "VOLUME_CREATE_REPLY")

    def create_container(self, expected, deadline):
        role = expected.get("role")
        target_id = expected.get("pid_mode", "").removeprefix("container:") if role == "observer" else None
        require(canonical(expected) == canonical(container_spec(self.scope, role, target_id)), "CONTAINER_SPEC")
        self._authorize("create_container")
        self.verify_platform(deadline)
        if role == "observer":
            target = self.inspect("container", target_id, deadline)
            container_identity(target, container_spec(self.scope, "target"))
        self._admit_image(expected, deadline)
        args = ["container", "create", "--name", expected["name"], "--pull", "never", "--network", "none",
            "--read-only", "--user", "999:999", "--cap-drop", "ALL", "--security-opt", "no-new-privileges:true",
            "--security-opt", "seccomp=" + self._profile_file(role), "--memory", str(expected["memory"]),
            "--memory-swap", str(expected["memory"]), "--cpus", "1", "--pids-limit", str(expected["pids_limit"]),
            "--ulimit", "core=0:0", "--restart", "no", "--init=false", "--ipc", "private", "--cgroupns", "private",
            "--log-driver", "none", "--no-healthcheck", "--workdir", "/", "--interactive", "--attach", "stdin", "--attach", "stdout", "--attach", "stderr"]
        if role == "observer":
            args += ["--pid", expected["pid_mode"]]
        for key, value in sorted(expected["labels"].items()):
            args += ["--label", key + "=" + value]
        for mount in expected["mounts"]:
            value = "type=volume,source=" + mount["name"] + ",target=" + mount["destination"] + ",volume-nocopy"
            args += ["--mount", value + (",readonly" if mount["read_only"] else "")]
        args += ["--entrypoint", expected["entrypoint"][0], expected["image"], *expected["command"]]
        self._authorize("create_container")
        raw = self._success(args, deadline)
        try:
            result = raw.decode("ascii").strip()
        except UnicodeError:
            raise Invalid("CONTAINER_CREATE_REPLY") from None
        hex_id(result)
        return result

    def open_actor(self, ref, expected, snapshot, budget, deadline):
        require(not self.scope["case_id"].startswith("N."), "VALIDATOR_ONLY")
        self._authorize("start")
        self._activation_context(budget, deadline)
        self.verify_platform(deadline)
        if self._context_lease is not None:
            require(self._context_lease._context["architecture"] == self.scope["architecture"], "CONTEXT_ARCHITECTURE")
        saved = validate_snapshot(snapshot)
        require(canonical(saved["scope"]) == canonical(self.scope) and set(saved["entries"]) == set((*VOLUMES, *ACTORS)) and
            all(row["reference"] is not None for row in saved["entries"].values()), "ACTIVATION_INVENTORY")
        role = expected.get("role")
        require(role in ACTORS and canonical(saved["entries"][role]["reference"]) == canonical(ref), "ACTIVATION_BINDING")
        registry = object.__new__(Registry)
        registry.scope, registry.entries = self.scope, saved["entries"]
        verify_attachments(registry, self, deadline)
        volumes = {role: saved["entries"][role]["reference"] for role in VOLUMES}
        target_id = expected.get("pid_mode", "").removeprefix("container:") if role == "observer" else None
        require(canonical(expected) == canonical(container_spec(self.scope, role, target_id)), "CONTAINER_SPEC")
        expected = registry.spec(role)
        ref = dict(saved["entries"][role]["reference"])
        for volume in VOLUMES:
            spec = volume_spec(self.scope, volume)
            actual = admit_volume(self.inspect("volume", spec["name"], deadline), spec)
            require(canonical(actual) == canonical(volumes.get(volume)), "VOLUME_REPLACED")
        if role == "observer":
            target = self.inspect("container", target_id, deadline)
            admit_container(target, container_spec(self.scope, "target"), volumes, phase="running")
        observed = self.inspect("container", ref["id"], deadline)
        admit_container(observed, expected, volumes, bound=ref)
        self._admit_image(expected, deadline)
        binding = {"architecture": self.scope["architecture"], "case_id": self.scope["case_id"], "invocation_sha256": sha(canonical(self.scope)),
            "container_id": ref["id"], "image": expected["image"], "role": expected["role"]}
        require(ref["id"] not in self._actor_streams, "ACTOR_ALREADY_OPENED")
        self._authorize("start")
        self._activation_context(budget, deadline)
        holder = []
        def dispatch_guard():
            # No Docker calls here: this guard also runs immediately before the
            # write, after authorizer latency and the sender's nonblocking pump.
            peer_role = "observer" if role == "target" else "target"
            pre_dispatch = holder and holder[0].phase in ("READY", "ADMISSION_READY")
            try:
                self._activation_context(budget, deadline)
                deadline.check()
                if self._context_lease is not None and holder and not holder[0].sent:
                    self._context_lease.check(deadline)
                if pre_dispatch:
                    admitted = self._native_admissions.get(role)
                    require(admitted is not None and admitted["stream"] is holder[0], "NATIVE_ADMISSION_REQUIRED")
                    peer = self._native_admissions.get(peer_role)
                    expected_phase = "ARMED" if role == "target" else "READY"
                    require(peer is not None, "NATIVE_OBSERVER_NOT_ARMED" if role == "target" else "NATIVE_TARGET_NOT_READY")
                    peer["stream"].require_quiet_live(expected_phase)
                    if role == "target":
                        require(self._oracle_session is not None, "ORACLE_NOT_READY")
                        self._oracle_session.require_ready()
                    # Every readiness poll must precede the final expiry checks:
                    # even a nonblocking oracle poll can cross a peer/lease end.
                    require(deadline.clock() < admitted["expires_at"], "NATIVE_ADMISSION_EXPIRED")
                    require(peer["stream"].deadline.clock() < peer["expires_at"], "NATIVE_ADMISSION_EXPIRED")
                    if self._context_lease is not None:
                        self._context_lease.check(deadline)
                if role == "observer" and holder and holder[0].phase == "HELD":
                    require(self._oracle_session is not None, "ORACLE_MATCH_REQUIRED")
                    self._oracle_session.authorize_resume(holder[0])
                    # Target loss or an early FINISHED while obtaining permission
                    # to resume also invalidates a previously matched oracle cut.
                    target = self._native_admissions.get("target")
                    require(target is not None, "ORACLE_TARGET_REQUIRED")
                    target["stream"].require_quiet_live("START_DISPATCHED")
                    target["stream"].deadline.check()
                    self._oracle_session.stream.deadline.check()
                    if self._context_lease is not None:
                        self._context_lease.check(deadline)
                self._activation_context(budget, deadline)
                deadline.check()
            except BaseException:
                if pre_dispatch:
                    self._native_admissions.clear()
                raise

        def before_input():
            self._authorize("actor_input")
            if holder and not holder[0].sent and role in ACTORS:
                current = None
                while current is None:
                    deadline.check()
                    current = self._runtime_binding(ref, expected, volumes, deadline, allow_created=True)
                    if current is None:
                        time.sleep(min(deadline.remaining(), 0.01))
                if ref["id"] in self._runtime_starts:
                    require(current == self._runtime_starts[ref["id"]], "NATIVE_ADMISSION_RESTART")
                else:
                    self._runtime_starts[ref["id"]] = current
            deadline.check()
            self._authorize("actor_input")
            dispatch_guard()
        try:
            stream = self.stream_factory([*self.prefix, "container", "start", "--attach", "--interactive", ref["id"]],
                binding, budget, deadline, before_input=before_input, before_write=dispatch_guard)
        except Exception:
            raise Invalid("DOCKER_TRANSPORT") from None
        holder.append(stream)
        try:
            if self._context_lease is not None:
                self._context_lease.check(deadline)
                stream.bind_admission_window(self._context_lease._context["not_after_ns"])
        except BaseException:
            stream.close()
            raise
        self._actor_streams[ref["id"]] = stream
        return stream

    def _runtime_binding(self, ref, expected, volumes, deadline, *, allow_created=False):
        value = self.inspect("container", ref["id"], deadline)
        phase = "created" if allow_created and type(value) is dict and type(value.get("State")) is dict and value["State"].get("Status") == "created" else "running"
        admit_container(value, expected, volumes, phase=phase, bound=ref)
        if phase == "created":
            return None
        integer(value.get("RestartCount"), 0, 0)
        started = timestamp(value["State"].get("StartedAt"))
        return {"reference": dict(ref), "host_pid": value["State"]["Pid"], "started_at": started, "restart_count": 0}

    def collect_native_admission(self, stream, ref, snapshot, preparation, context, deadline):
        """Read four bounded actor frames and join them to live owned metadata.

        The expected kernel/clock context is an independently trusted controller
        input, never inferred from the actor being admitted. The oracle uses its
        interpreter/source identities and private PID namespace. Ptrace/slot
        capability proof and full trial acceptance remain separate.
        """
        role = ref.get("role") if type(ref) is dict else None
        require(role in ACTORS, "NATIVE_ADMISSION_ROLE")
        hex_id(ref.get("id"))
        require(self._actor_streams.get(ref.get("id")) is stream and stream is not None, "NATIVE_ADMISSION_STREAM")
        try:
            self._authorize("runtime_admission")
            require(role not in self._native_admissions, "NATIVE_ADMISSION_DUPLICATE")
            validate_preparation(preparation)
            require(preparation["architecture"] == self.scope["architecture"], "ADMISSION_ARCHITECTURE")
            if self._context_lease is not None:
                expected_context = self._context_lease.view(self.scope["case_id"], self.scope_sha256, preparation, deadline)
                require(context is self._context_lease or context == expected_context, "CONTEXT_LEASE_BINDING")
                context = expected_context
            else:
                require(not isinstance(context, ContextLease), "CONTEXT_FOREIGN_LEASE")
            runtime_admission.validate_context(context)
            require(context["yama_scope"] == 0, "C0_SIBLING_POLICY")
            require(context["architecture"] == preparation["architecture"], "ADMISSION_ARCHITECTURE")
            require(stream.sent_admission_window_end_ns == context["not_after_ns"], "NATIVE_ADMISSION_WINDOW_BINDING")
            saved = validate_snapshot(snapshot)
            require(canonical(saved["scope"]) == canonical(self.scope) and set(saved["entries"]) == set((*VOLUMES, *ACTORS)) and
                all(row["reference"] is not None for row in saved["entries"].values()), "ACTIVATION_INVENTORY")
            require(canonical(saved["entries"][role]["reference"]) == canonical(ref), "NATIVE_ADMISSION_BINDING")
            require(stream.sent and stream.phase is None and not stream.closed and stream.admission_frames == [], "NATIVE_ADMISSION_PHASE")
            require(stream.deadline is deadline and deadline.remaining() <= LIMITS["admission_ms"] / 1000, "NATIVE_ADMISSION_DEADLINE")
            binding = {"architecture": self.scope["architecture"], "case_id": self.scope["case_id"], "invocation_sha256": self.scope_sha256,
                "container_id": ref["id"], "image": self.scope["images"][role], "role": role}
            require(stream.binding == binding, "NATIVE_ADMISSION_BINDING")
            for actor in ACTORS:
                require(preparation["artifacts"][actor + "_profile"] == self.scope["profiles"][actor], "NATIVE_ADMISSION_PROFILE")
            registry = object.__new__(Registry)
            registry.scope, registry.entries = self.scope, saved["entries"]
            volumes = {item: saved["entries"][item]["reference"] for item in VOLUMES}
            def observed(actor):
                reference = saved["entries"][actor]["reference"]
                return self._runtime_binding(reference, registry.spec(actor), volumes, deadline)
            verify_attachments(registry, self, deadline)
            self.verify_platform(deadline)
            before = observed(role)
            require(self._runtime_starts.get(ref["id"]) == before, "NATIVE_ADMISSION_RESTART")
            target = None
            if role in ("observer", "oracle"):
                target = self._native_admissions.get("target")
                require(target is not None and target["stream"].phase == "READY" and not target["stream"].closed, "NATIVE_ADMISSION_TARGET_REQUIRED")
                target["stream"].deadline.check()
                target["stream"].require_admission_ready()
                require(observed("target") == target["metadata"], "NATIVE_ADMISSION_TARGET_RESTART")
            for phase in runtime_admission.PHASES:
                stream.receive(phase)
            ready = stream.receive({"target": "READY", "observer": "ADMISSION_READY", "oracle": "ORACLE_READY"}[role])
            if role == "oracle":
                require(ready["source_sha256"] == preparation["artifacts"]["oracle_worker_source"], "ORACLE_SOURCE")
            stream.require_admission_ready()
            validated = runtime_admission.validate(stream.admission_frames, binding, preparation, context,
                target=target["validated"] if target else None)
            if len(self._native_admissions) == len(ACTORS) - 1:
                peers = {key: entry["validated"] for key, entry in self._native_admissions.items()}
                peers[role] = validated
                joined = trial_admission(saved, preparation, context, {key: item["frames"] for key, item in peers.items()})
                require(joined == {key: runtime_admission.summary(item) for key, item in peers.items()}, "TRIAL_ADMISSION_CHANGED")
            require(observed(role) == before, "NATIVE_ADMISSION_RESTART")
            if target is not None:
                target["stream"].deadline.check()
                target["stream"].require_admission_ready()
                require(observed("target") == target["metadata"], "NATIVE_ADMISSION_TARGET_RESTART")
            verify_attachments(registry, self, deadline)
            deadline.check()
            self._authorize("runtime_admission")
            # Metadata/attachment checks and the authorizer can take time or
            # observe a now-dead transport. Admission is decided after them.
            stream.require_admission_ready()
            if target is not None:
                target["stream"].require_admission_ready()
                target["stream"].deadline.check()
            deadline.check()
            if self._context_lease is not None:
                self._context_lease.check(deadline)
            self._native_admissions[role] = {"stream": stream, "validated": validated, "metadata": before, "expires_at": deadline.end}
            result = runtime_admission.summary(validated)
            result["metadata_sha256"] = sha(canonical(before))
            result["evidence_kind"] = "docker_bound_native_frames" if self.evidence_kind == "docker_metadata_only" else "simulated"
            require(len(canonical(result)) <= LIMITS["receipt_bytes"], "NATIVE_ADMISSION_RECEIPT_BOUND")
            return result
        except BaseException as error:
            self._native_admissions.pop(role, None)
            try:
                stream.close()
            except Exception:
                pass  # Remote cleanup is still an independent watchdog obligation.
            if not isinstance(error, Exception):
                raise
            raise Invalid("NATIVE_ADMISSION_REJECTED") from None

    def open_oracle(self, ref, snapshot, preparation, context, budget, deadline):
        from oracle_bridge import OracleSession
        require(self._oracle_session is None and type(ref) is dict and ref.get("role") == "oracle", "ORACLE_DUPLICATE")
        validate_preparation(preparation)
        require(preparation["architecture"] == self.scope["architecture"], "ADMISSION_ARCHITECTURE")
        expected_context = context.view(self.scope["case_id"], self.scope_sha256, preparation, deadline) if isinstance(context, ContextLease) else runtime_admission.validate_context(context)
        require(expected_context["architecture"] == self.scope["architecture"], "ADMISSION_ARCHITECTURE")
        registry = object.__new__(Registry)
        saved = validate_snapshot(snapshot)
        registry.scope, registry.entries = self.scope, saved["entries"]
        stream = self.open_actor(ref, registry.spec("oracle"), snapshot, budget, deadline)
        try:
            if self._context_lease is None:
                stream.bind_admission_window(runtime_admission.validate_context(context)["not_after_ns"])
            stream.send_oracle_case()
            self.collect_native_admission(stream, ref, snapshot, preparation, context, deadline)
            session = OracleSession(self, stream, ref, snapshot, preparation)
            session.initialize()
            self._oracle_session = session
            return session
        except BaseException:
            self._native_admissions.pop("oracle", None)
            stream.close()
            raise

    def _owned(self, ref, deadline):
        require(type(ref) is dict and ref.get("kind") in ("container", "volume"), "RESOURCE_REFERENCE")
        if ref["kind"] == "container":
            exact(ref, ("kind", "role", "name", "id", "created", "spec_sha256"))
            require(ref["role"] in ACTORS and ref["name"] == name(self.scope, ref["role"]), "RESOURCE_REFERENCE")
            hex_id(ref["id"])
            observed = self.inspect("container", ref["id"], deadline)
            require(type(observed) is dict and observed.get("Id") == ref["id"] and observed.get("Created") == ref["created"] and
                observed.get("Name") == "/" + ref["name"] and observed.get("Image") == self.scope["images"][ref["role"]] and
                type(observed.get("Config")) is dict and observed["Config"].get("Labels") == labels(self.scope, ref["role"]), "CONTAINER_OWNER")
            return observed
        exact(ref, ("kind", "role", "name", "created", "mountpoint", "spec_sha256"))
        require(ref["role"] in VOLUMES, "RESOURCE_REFERENCE")
        spec = volume_spec(self.scope, ref["role"])
        actual = admit_volume(self.inspect("volume", spec["name"], deadline), spec)
        require(canonical(actual) == canonical(ref), "VOLUME_OWNER")
        return actual

    def kill(self, ref, deadline):
        require(ref.get("kind") == "container", "KILL_KIND")
        self._authorize("cleanup")
        self._daemon(deadline)
        self._owned(ref, deadline)
        self._success(["container", "kill", "--signal", "KILL", ref["id"]], deadline)

    def wait(self, ref, deadline):
        require(ref.get("kind") == "container", "WAIT_KIND")
        self._authorize("cleanup")
        self._daemon(deadline)
        self._owned(ref, deadline)
        raw = self._success(["container", "wait", ref["id"]], deadline)
        require(raw.strip().isdigit() and 0 <= int(raw.strip()) <= 255, "WAIT_REPLY")

    def remove(self, ref, deadline):
        self._authorize("cleanup")
        self._daemon(deadline)
        observed = self._owned(ref, deadline)
        if ref["kind"] == "container":
            require(type(observed.get("State")) is dict and observed["State"].get("Running") is False and
                type(observed["State"].get("Pid")) is int and observed["State"]["Pid"] == 0, "QUIESCENCE")
            selector = ref["id"]
        else:
            require(self.attachments(ref["name"], deadline) == [], "FOREIGN_ATTACHMENT")
            selector = ref["name"]
        self._success([ref["kind"], "rm", selector], deadline)


def verify_attachments(registry, backend, deadline):
    for volume in VOLUMES:
        ref = registry.entries.get(volume, {}).get("reference")
        if ref is None:
            continue
        current = admit_volume(backend.inspect("volume", ref["name"], deadline), registry.spec(volume))
        require(canonical(current) == canonical(ref), "VOLUME_REPLACED")
        expected = []
        for role in ACTORS:
            actor = registry.entries.get(role, {}).get("reference")
            if actor and any(mount["name"] == ref["name"] for mount in registry.spec(role)["mounts"]):
                expected.append(actor["id"])
        require(backend.attachments(ref["name"], deadline) == sorted(expected), "FOREIGN_ATTACHMENT")


def prepare_resources(registry, backend, deadline):
    """Metadata-only creation policy; a journal/watchdog acknowledgement precedes mutation."""
    require(not registry.failed and not registry.scope["case_id"].startswith("N."), "PREPARATION_STATE")
    try:
        backend.verify_platform(deadline)
        for role in (*VOLUMES, *ACTORS):
            deadline.check()
            kind = "volume" if role in VOLUMES else "container"
            require(backend.inspect(kind, name(registry.scope, role), deadline) is None, "RESOURCE_EXISTS")
            registry.candidate(role)
            spec = registry.spec(role)
            if kind == "volume":
                backend.create_volume(spec, deadline)
                observed = backend.inspect(kind, spec["name"], deadline)
            else:
                container_id = backend.create_container(spec, deadline)
                observed = backend.inspect(kind, container_id, deadline)
                require(type(observed) is dict and observed.get("Id") == container_id, "CREATION_ID")
            registry.bind(role, observed)
            verify_attachments(registry, backend, deadline)
        return {"metadata_admission": "PASS", "containers_started": 0, "runtime_process_admission": "pending", "execution_authorized": False}
    except BaseException:
        registry.failed = True
        raise
