"""One-shot C0 controller rehearsal. No actor creation, CLI or approval authority.

Only already-admitted benign fixture streams may be driven here. Independent
production of the whole-lifetime measurements is still a live-host obligation.
"""
import copy

from contracts import DOMAIN, LIMITS, TRIALS, Invalid, canonical, clock_ns, decode, digest, exact, hold_bound, integer, receipt, require, sha
from controller import Coordinator, native_message
from docker_backend import DockerProcessStream, command, trial_admission
from owned_resources import ACTORS, VOLUMES, admit_container, container_spec, validate_snapshot
from runtime_admission import native_frame, validate_context
from watchdog import validate_cleanup


FAILURES = {
    "before-seize-loss": "TARGET_READY", "seized-loss": "OBSERVER_ARMED",
    "held-loss": "HELD", "controller-loss": "HELD", "transport-eof": "HELD",
    "backpressure": "TARGET_STARTED", "hold-deadline": "ORACLE_MATCHED", "target-exit": "TARGET_STARTED",
}
CONTROLS = ("executable", "process_generation", "namespace", "instruction", "invocation", "boundary",
    "receipt_order", "stop_reason", "capability", "confinement", "request_scope", "wire_disclosure")
VM_ORDINAL = {"a.0": 1, "a.1": 2, "b.0": 3, "b.1": 4, "b.7": 5, "a.7": 6}


def plan(case):
    require(type(case) is str and case in TRIALS, "CASE")
    parts = case.split(".")
    if parts[0] == "N":
        return {"kind": "validator_only", "control": CONTROLS[int(parts[1]) - 1]}
    if parts[0] == "F":
        return {"kind": "invalid_experiment", "fault": parts[1], "after": FAILURES[parts[1]],
            "ordinal": 129, "boundary": "P1.pre.129"}
    ordinal = 1
    if parts[0] == "P1":
        ordinal = int(parts[2])
    elif parts[0] == "P2":
        ordinal = VM_ORDINAL[".".join(parts[1:3])]
    return {"kind": "positive", "ordinal": ordinal, "boundary": ".".join(parts[:-1])}


def held_receipt(peers, preparation, message):
    """Wrap only a validated, stream-bound HELD; no raw addresses or witness data."""
    message = native_message(canonical(message), "HELD")
    target = peers["target"]
    case = target["case_id"]
    selected = plan(case)
    require(selected["kind"] != "validator_only" and message["ordinal"] == selected["ordinal"], "BOUNDARY_ORDINAL")
    # The fixed implementation has an initial stop, a hit at each ordinal
    # and a step for each *earlier* hit. Every hit reads at least the pointer,
    # magic and ordinal, plus one instruction word and the selected pre-witness.
    ordinal = selected["ordinal"]
    require(message["events"] == 2 * ordinal and message["read_bytes"] % 8 == 0 and
        message["read_bytes"] >= 8 * (3 * ordinal + 2), "BOUNDARY_ACCOUNTING")
    boundary = {"id": selected["boundary"], "manifest": preparation["artifacts"]["instruction_manifest"]}
    binding = {"case_id": case, "role": "observer", "invocation_sha256": target["invocation_sha256"],
        "artifacts_sha256": sha(canonical(preparation["artifacts"])), "sequence": 0, "previous": None}
    payload = {"identity_sha256": target["identity_sha256"], "boundary_sha256": sha(canonical(boundary)),
        "stop": "hardware_execution_breakpoint", **{key: message[key] for key in ("events", "ordinal", "read_bytes")}}
    raw = canonical({**binding, "domain": DOMAIN, "version": 1, "phase": "held", "payload": payload})
    return receipt(raw, **binding)


def resume_stamp(context, start, lower, upper, now):
    clock_ns(now, clock_ns(upper, clock_ns(lower, clock_ns(start, context["not_before_ns"]))))
    error = 2 * context["resolution_ns"]
    require(now < context["not_after_ns"] and now - lower + error < LIMITS["hold_ns"] and
        now - start + error < LIMITS["pause_ns"], "TRIAL_DEADLINE")
    return now


def timing(context, armed_from_ns, held, dispatch_ns, final, finished_ns):
    """One enclosing interval charges *every* pause including seize and scheduling.

    The final target store can be later than the selected continuation. Charging
    the whole tail is conservative; neither the write nor the observer's ACK
    serves as an end. All timestamps must be from the same Linux clock domain.
    """
    ctx = validate_context(context)
    start = clock_ns(armed_from_ns, ctx["not_before_ns"])
    pre = clock_ns(held["lower_ns"], start)
    observed = clock_ns(held["upper_ns"], pre)
    dispatch = clock_ns(dispatch_ns, observed)
    post = clock_ns(final["post_ns"], dispatch)
    end = clock_ns(finished_ns, post)
    require(end <= ctx["not_after_ns"], "TRIAL_EXPIRED")
    uncertainty = ctx["resolution_ns"]
    domain = {key: ctx[key] for key in ("kernel_boot_sha256", "ns_device", "time_ns", "time_offsets_sha256", "resolution_ns")}
    witness = {"action": "resume", "clock_domain_sha256": sha(canonical(domain)), "uncertainty_ns": uncertainty,
        "pre_witness_ns": pre, "dispatch_ns": dispatch, "post_continuation_ns": post, "confirmed_stop_ns": None}
    bound = hold_bound(witness)["value"]
    aggregate = end - start + 2 * uncertainty
    require(aggregate <= LIMITS["pause_ns"], "AGGREGATE_PAUSE")
    return {"witness": witness, "hold_upper_ns": bound, "aggregate_pause_upper_ns": aggregate,
        "arm_begin_ns": start, "finished_observed_ns": end}


def _task_lifetime(row, identities, admitted, bounds, stopped):
    """Check the closed per-role event sequence against the admitted generation."""
    role = row["role"]
    main = identities[role]
    heartbeat = role == "target" and main["case_id"].startswith("P3.heartbeat.")
    events = row["task_events"]
    # Two successive workers have the same peak as one worker. Accept only
    # the complete sequence, never an inferred lifetime from a peak or a poll.
    kinds = ("main", "thread", "exit", "exit") if heartbeat else ("main", "exit")
    require(type(events) is list and len(events) == len(kinds), "TASK_COUNT")
    previous = row["from_ns"]
    for seq, (event, kind) in enumerate(zip(events, kinds)):
        exact(event, ("seq", "kind", "at_ns", "pid", "tid", "start_ticks"))
        integer(event["seq"], seq, seq)
        require(event["kind"] == kind, "TASK_ORDER")
        previous = clock_ns(event["at_ns"], previous)
        integer(event["pid"], main["pid"], main["pid"])
        integer(event["tid"], 1, 4194304)
        integer(event["start_ticks"], main["start_ticks"])

    for event in (events[0], events[-1]):
        require(event["tid"] == main["tid"] and event["start_ticks"] == main["start_ticks"], "TASK_MAIN")
    witness = bounds["witness"]
    # The observer can exit after dispatch; the oracle serves the final read
    # after FINISHED. The target may exit before FINISHED reaches the controller.
    earliest_exit = {"observer": witness["dispatch_ns"], "target": witness["post_continuation_ns"],
        "oracle": bounds["finished_observed_ns"]}[role]
    require(events[0]["at_ns"] <= admitted and earliest_exit <= events[-1]["at_ns"] <= stopped, "TASK_INTERVAL")
    if heartbeat:
        created, exited = events[1:3]
        # Only the observer shares the target PID namespace.
        require(created["tid"] not in (main["tid"], identities["observer"]["tid"]) and
            all(created[k] == exited[k] for k in ("tid", "start_ticks")), "TASK_THREAD")
        require(bounds["arm_begin_ns"] <= created["at_ns"] <= witness["pre_witness_ns"] and
            witness["post_continuation_ns"] <= exited["at_ns"] <= bounds["finished_observed_ns"], "TASK_HEARTBEAT")
    peak = len(events) // 2
    integer(row["tasks_peak"], peak, peak)


def confinement(raw, admission, frames, bounds, end, collected):
    """Validate separate lifetime inventories against the rejoined frames and timing."""
    exact(raw, ACTORS)
    exact(frames, ACTORS)
    exact(admission, ACTORS)
    identities = {role: native_frame(frames[role][0], "IDENTITY") for role in ACTORS}
    clocks = {role: native_frame(frames[role][3], "CLOCK")["monotonic_ns"] for role in ACTORS}
    clock_ns(bounds["arm_begin_ns"], max(clocks.values()))
    clock_ns(collected, clock_ns(end, bounds["finished_observed_ns"]))
    peaks = {}
    for role in ACTORS:
        row = decode(raw[role], LIMITS["receipt_bytes"])
        exact(row, ("role", "invocation_sha256", "container_sha256", "identity_sha256", "observation_sha256",
            "from_ns", "until_ns", "memory_peak", "tasks_peak", "task_events", "restarts", "oom_events", "unexpected_tasks",
            "policy_changes", "identity_changes", "lost_events"))
        for key in ("role", "invocation_sha256", "container_sha256", "identity_sha256", "observation_sha256"):
            require(row[key] == admission[role][key], "MONITOR_BINDING")
        require(row["role"] == role and row["identity_sha256"] == sha(frames[role][0]) and
            row["observation_sha256"] == sha(b"".join(frames[role])), "MONITOR_GENERATION")
        sample = native_frame(frames[role][2], "RESOURCES")
        require(clock_ns(row["from_ns"], 1) <= min(clocks.values()), "MONITOR_INTERVAL")
        require(clock_ns(row["until_ns"], end) <= collected, "MONITOR_FUTURE")
        for key in ("restarts", "oom_events", "unexpected_tasks", "policy_changes", "identity_changes", "lost_events"):
            integer(row[key], 0, 0)
        _task_lifetime(row, identities, clocks[role], bounds, end)
        peaks[role] = integer(row["memory_peak"], sample["memory_peak"], LIMITS[role + "_memory"])
    return peaks


def cleanup_receipt(reply, snapshot, reason="requested"):
    # WatchdogProcess.close/wait_for_cleanup separately reconcile the original
    # journal, acknowledged prefixes, file identity and supervisor exit.
    saved = validate_snapshot(snapshot)
    require(saved["generation"] == 10, "CLEANUP_PARTIAL")
    exact(reply, ("kind", "reason", "journal_intact", "result", "journal_sha256", "journal_identity_sha256"))
    require(reply["kind"] == "cleanup" and reply["reason"] == reason and reply["journal_intact"] is True, "WATCHDOG_TRIGGER")
    digest(reply["journal_sha256"])
    digest(reply["journal_identity_sha256"])
    result = validate_cleanup(reply["result"], saved)
    require(result["complete"] and result["evidence_kind"] == "simulated", "CLEANUP_UNPROVEN")
    return {"inventory_sha256": sha(canonical({"snapshot": saved, "watchdog": reply})),
        "all_owned_absent": True, "independent_inspection": True, "unresolved": []}


def failure_receipt(snapshot, fault, reply):
    """A matching loss and reconciled cleanup still describe an invalid trial."""
    saved = validate_snapshot(snapshot)
    selected = plan(saved["scope"]["case_id"])
    require(selected["kind"] == "invalid_experiment", "FAILURE_CASE")
    exact(fault, ("invocation_sha256", "fault", "after", "detected_ns", "absent_ns", "evidence_sha256"))
    require(fault["invocation_sha256"] == sha(canonical(saved["scope"])) and
        all(fault[key] == selected[key] for key in ("fault", "after")), "FAILURE_BINDING")
    digest(fault["evidence_sha256"])
    start = clock_ns(fault["detected_ns"], 1)
    end = clock_ns(fault["absent_ns"], start)
    require(end - start <= LIMITS["cleanup_ms"] * 1000000, "CLEANUP_DEADLINE")
    absence = cleanup_receipt(reply, saved, "owner_eof" if selected["fault"] == "controller-loss" else "requested")
    require(fault["evidence_sha256"] == reply["journal_sha256"], "FAILURE_JOURNAL")
    return {"case_id": saved["scope"]["case_id"], "status": "INVALID", "fault_sha256": sha(canonical(fault)),
        "cleanup": absence, "runtime_evidence": False, "execution_authorized": False, "native_trials_run": 0}


class Rehearsal:
    """Drive just the positive path of a pre-admitted synthetic invocation.

    The watchdog already owns the complete registry before construction.
    Test fixtures provide a common monotonic clock and a separate lifetime
    inventory. They are never accepted as live runtime or calibration evidence.
    """
    def __init__(self, backend, watchdog, preparation, context, clock, monitor):
        require(backend.evidence_kind == "simulated" and backend.runner is not command and
            backend.stream_factory is not DockerProcessStream, "LIVE_RUNNER_UNAVAILABLE")
        self.snapshot = validate_snapshot(watchdog.state.current)
        require(self.snapshot["scope"] == backend.scope and not watchdog.closed, "WATCHDOG_SCOPE")
        self.backend, self.watchdog = backend, watchdog
        self.case = backend.scope["case_id"]
        require(plan(self.case)["kind"] == "positive", "NOT_POSITIVE")
        self.context = validate_context(context)
        self.preparation = copy.deepcopy(preparation)
        self.clock, self.monitor = clock, monitor
        self.model = Coordinator(self.case, sha(canonical(self.snapshot["scope"])))
        self.receipts, self.used, self.failure = [], False, None
        self.last_ns = self.context["not_before_ns"]
        self.budget = None

    def _now(self, earliest=1):
        self.last_ns = clock_ns(self.clock(), max(self.last_ns, earliest))
        return self.last_ns

    def _event(self, kind, evidence):
        payload = evidence if kind in ("ACTUAL_END", "ABSENCE_VERIFIED", "INVALID") else {"evidence_sha256": sha(canonical(evidence))}
        event = {"case_id": self.case, "invocation_sha256": self.model.invocation_sha256,
            "sequence": self.model.count, "previous": self.model.previous, "kind": kind, "payload": payload}
        # Do not wait for the end of a trial to reconcile controller output
        # with the bytes already consumed by the peers. Preserve a bounded
        # local failure record even if no further output can be accepted.
        if kind != "INVALID" and not self.model.failed:
            self.budget.frame()
            self.budget.consume(len(canonical(event)))
        self.model.advance(event)
        self.receipts.append(event)

    def _join(self):
        backend = self.backend
        backend._authorize("trial_dispatch")
        require(not self.watchdog.closed and self.watchdog.state.current == self.snapshot, "WATCHDOG_SCOPE")
        exact(backend._native_admissions, ACTORS)
        streams = {role: entry["stream"] for role, entry in backend._native_admissions.items()}
        frames = {role: stream.admission_frames for role, stream in streams.items()}
        peers = trial_admission(self.snapshot, self.preparation, self.context, frames)
        for role, stream in streams.items():
            entry = backend._native_admissions[role]
            require(not isinstance(stream, DockerProcessStream) and backend._actor_streams.get(peers[role]["container_sha256"]) is stream and
                stream.binding == entry["validated"]["binding"] and entry["validated"]["frames"] == frames[role] and
                entry["validated"]["context_sha256"] == peers[role]["context_sha256"] and
                entry["validated"]["preparation_sha256"] == peers[role]["preparation_sha256"] and
                stream.budget is streams["target"].budget, "TRIAL_STREAM")
            require(backend._runtime_starts.get(stream.binding["container_id"]) == entry["metadata"] and
                entry["metadata"]["reference"] == self.snapshot["entries"][role]["reference"], "TRIAL_GENERATION")
        session = backend._oracle_session
        require(session is not None and session.stream is streams["oracle"] and session.snapshot == self.snapshot, "TRIAL_ORACLE")
        session.require_ready()
        for role in ("observer", "target"):
            streams[role].require_admission_ready()
        self.budget = streams["target"].budget
        self._event("ADMITTED", peers)
        self._event("TARGET_READY", {"target": streams["target"].last_message_sha256, "oracle": session.previous})
        return streams, peers, frames, session

    def _exit(self, deadline):
        """Require stable, zero-exit Docker state for all three original generations."""
        volumes = {role: self.snapshot["entries"][role]["reference"] for role in VOLUMES}
        def sample():
            result = {}
            for role in ACTORS:
                ref = self.snapshot["entries"][role]["reference"]
                actual = self.backend.inspect("container", ref["id"], deadline)
                original = self.backend._runtime_starts[ref["id"]]
                parent = self.snapshot["entries"]["target"]["reference"]["id"] if role == "observer" else None
                admit_container(actual, container_spec(self.snapshot["scope"], role, parent), volumes, phase="cleanup", bound=ref)
                state = actual["State"]
                integer(actual.get("RestartCount"), 0, 0)
                require(state.get("StartedAt") == original["started_at"] and state["Running"] is False and state["Pid"] == 0
                    and state["Status"] == "exited" and state["ExitCode"] == 0 and not state["OOMKilled"], "TRIAL_EXIT")
                result[role] = sha(canonical(actual))
            return result
        before = sample()
        require(before == sample(), "TRIAL_EXIT_CHANGED")
        deadline.check()
        return before

    def _drive(self):
        streams, peers, frames, session = self._join()
        observer, target = streams["observer"], streams["target"]
        start = self._now(max(native_frame(rows[3], "CLOCK")["monotonic_ns"] for rows in frames.values()))
        require(start < self.context["not_after_ns"], "TRIAL_EXPIRED")
        for stream in streams.values():
            limit = stream.deadline
            limit.end = min(limit.end, limit.clock() + LIMITS["observation_ms"] / 1000)
        observer.arm_observer()
        self._event("OBSERVER_ARMED", observer.receive("ARMED"))
        target.start_target()
        self._event("TARGET_STARTED", {"arm_begin_ns": start, "target": peers["target"]["identity_sha256"]})
        held = observer.receive("HELD")
        seen = self._now()
        selected = held_receipt(peers, self.preparation, held)
        target.budget.frame()
        target.budget.consume(len(canonical(selected)))
        self._event("HELD", {"receipt": selected, "seen_ns": seen})
        cut = session.observe_held(observer)
        self._event("ORACLE_MATCHED", cut)
        lower, upper = cut["payload"]["lower_ns"], cut["payload"]["upper_ns"]
        require(start <= lower <= seen <= upper, "TRIAL_CUT_ORDER")
        def check_resume():
            return resume_stamp(self.context, start, lower, upper, self._now(upper))
        dispatch = observer.resume_observer(dispatch_check=check_resume)
        self._event("RESUME_DISPATCHED", {"dispatch_ns": dispatch, "response": observer.receive("CONTINUATION_DISPATCHED")})
        target.receive("FINISHED")
        finished = self._now()
        final = session.observe_final(target)
        bounds = timing(self.context, start, cut["payload"], dispatch, final["payload"], finished)
        self._event("ACTUAL_END", bounds["witness"])
        observer.finish_transport()
        target.finish_transport()
        session.close()
        closure = session.closure(target.deadline)
        client = closure["client"]
        if session.client_history.enabled:
            require(client["bytes"] == 1024 and client["eof"] and not client["transport_error"], "CLIENT_INCOMPLETE")
            if self.case.startswith("P3.received."):
                require(cut["payload"]["client"]["bytes"] == 1024, "CLIENT_NOT_RECEIVED")
            else:
                require(client["complete_after_cut"], "CLIENT_MISSING_LATE_COMPLETION")
        exits = self._exit(target.deadline)
        require(all(exits[role] == value for role, value in closure["remote_observations"].items()), "TRIAL_EXIT_CHANGED")
        stopped = self._now()
        raw = self.monitor()
        collected = self._now()
        peaks = confinement(raw, peers, frames, bounds, stopped, collected)
        for row in raw.values():
            target.budget.frame()
            target.budget.consume(len(row))
        target.deadline.check()
        require(collected < self.context["not_after_ns"] and collected - start <= LIMITS["observation_ms"] * 1000000, "TRIAL_DURATION")
        if session.client_history.enabled:
            # The pre-send and last-byte fixtures send the remaining bytes
            # after their (only) post marker. A completion after the cut but
            # before that marker is inconsistent with the prepared target.
            earliest, latest = (start, dispatch) if self.case.startswith("P3.received.") else (final["payload"]["post_ns"], stopped)
            require(earliest <= client["complete_ns"] <= latest, "CLIENT_COMPLETION_CLOCK")
        self._event("TARGET_FINISHED", {"final": final, "closure": closure, "exits": exits})
        metrics = {"bounds": bounds, "memory_peak": peaks, "held_receipt": selected, "held_seen_ns": seen,
            "oracle_cut_ns": upper, "exit_observed_ns": stopped, "monitor_collected_ns": collected,
            "monitor_sha256": sha(b"".join(raw[role] for role in ACTORS)), "client": client}
        self._event("CLEANUP_REQUIRED", metrics)
        return metrics

    def _cleanup(self):
        # Keep the watchdog trigger in a finally block even on lost time or
        # transport. A clean local EOF never counts as a disposal receipt.
        failed = False
        try:
            try:
                begin = self._now()
            except Exception:
                failed = True
            for stream in self.backend._actor_streams.values():
                try:
                    stream.close()
                except Exception:
                    failed = True
        finally:
            reply = self.watchdog.close()
        require(not failed, "CLEANUP_LOCAL")
        absence = cleanup_receipt(reply, self.snapshot)
        end = self._now()
        require(end - begin <= LIMITS["cleanup_ms"] * 1000000, "CLEANUP_DEADLINE")
        return absence, {"begin_ns": begin, "end_ns": end, "journal_sha256": reply["journal_sha256"]}

    def run(self):
        require(not self.used, "TRIAL_REPLAY")
        self.used = True
        absence = cleanup = None
        try:
            try:
                metrics = self._drive()
            finally:
                absence, cleanup = self._cleanup()
            self._event("ABSENCE_VERIFIED", absence)
            totals = {"frames": self.budget.frames, "bytes": self.budget.bytes}
        except Exception:
            phase = self.model.phase
            self._event("INVALID", {"cleanup_required": True})
            if absence is not None:
                self._event("ABSENCE_VERIFIED", absence)
            self.failure = {"case_id": self.case, "status": "INVALID", "after": phase, "receipts": self.receipts,
                "cleanup": cleanup, "evidence_kind": "simulated", "runtime_evidence": False,
                "execution_authorized": False, "native_trials_run": 0}
            raise Invalid("TRIAL_INVALID") from None
        return {"case_id": self.case, "status": "REHEARSED", "receipts": self.receipts, "metrics": metrics,
            "cleanup": cleanup, "totals": totals,
            "evidence_kind": "simulated", "runtime_evidence": False, "execution_authorized": False, "native_trials_run": 0}
