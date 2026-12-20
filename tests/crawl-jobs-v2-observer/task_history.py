"""Check private source records before producing a per-role monitor frame.

The caller must supply trusted, separately captured source cursors and exit
observations. This module has no kernel, transport or admission authority.
"""
from contracts import LIMITS, TRIALS, canonical, clock_ns, decode, digest, exact, integer, require, sha


def scope(peer):
    # These fields are known before launch. The controller subsequently checks
    # the main task against the original IDENTITY frame, including start ticks.
    require(peer["role"] in ("target", "observer", "oracle"), "TASK_ROLE")
    require(peer["case_id"] in TRIALS and not peer["case_id"].startswith("N."), "TASK_CASE")
    return sha(canonical({"role": peer["role"], "case_id": peer["case_id"], **{k: digest(peer[k]) for k in
        ("invocation_sha256", "container_sha256", "context_sha256", "preparation_sha256")}}))


def _record(raw, fields):
    value = decode(raw, LIMITS["receipt_bytes"])
    exact(value, fields)
    return value


def _task(row):
    return (integer(row["pid"], 1, 4194304), integer(row["tid"], 1, 4194304),
        integer(row["start_ticks"], 1))


def history(peer, *, armed, events, drained, confirmations):
    """Normalize only a complete, loss-free interval from one dedicated stream.

    The opening snapshot precedes creation. The closing snapshot must be taken
    after a producer barrier and drain, not computed from the received list.
    Counters are cumulative and cannot wrap within a window.
    """
    first = _record(armed, ("scope", "epoch", "at_ns", "next_seq", "dropped"))
    require(first["scope"] == scope(peer), "TASK_SCOPE")
    digest(first["epoch"])
    window = sha(armed)
    last = _record(drained, ("window", "epoch", "at_ns", "next_seq", "dropped", "drained"))
    # The producer must report its current generation at the barrier. Echoing
    # a window identifier by itself cannot detect a reset of both counters.
    require(last["epoch"] == first["epoch"], "TASK_SOURCE_RESET")
    require(last["window"] == window and last["drained"] is True, "TASK_BARRIER")
    begin = clock_ns(first["at_ns"], 1)
    end = clock_ns(last["at_ns"], begin)
    require(integer(first["dropped"]) == integer(last["dropped"]), "TASK_LOSS")
    offset = integer(first["next_seq"])
    count = integer(last["next_seq"], offset) - offset
    heartbeat = peer["role"] == "target" and peer["case_id"].startswith("P3.heartbeat.")
    kinds = ("main", "thread", "exit", "exit") if heartbeat else ("main", "exit")
    require(type(events) is list and len(events) == count == len(kinds), "TASK_INCOMPLETE")
    require(type(confirmations) is list and len(confirmations) == count // 2, "TASK_EXIT_COUNT")

    normalized, live, closed = [], {}, {}
    previous = begin + 1
    for i, (raw, kind) in enumerate(zip(events, kinds)):
        row = _record(raw, ("window", "seq", "kind", "at_ns", "pid", "tid", "start_ticks"))
        require(row["window"] == window and row["kind"] == kind, "TASK_SOURCE")
        integer(row["seq"], offset + i, offset + i)
        previous = clock_ns(row["at_ns"], previous)
        require(previous <= end, "TASK_WINDOW")
        task = _task(row)
        if kind == "exit":
            require(task in live, "TASK_UNPAIRED")
            require((task[0] == task[1]) == (len(live) == 1), "TASK_EXIT_ORDER")
            closed[task] = (live.pop(task), previous)
        else:
            pid, tid, _ = task
            if kind == "main":
                require(pid == tid, "TASK_LEADER")
            else:
                require(pid == normalized[0]["pid"] and tid != pid and
                    task[2] >= normalized[0]["start_ticks"], "TASK_WORKER")
            live[task] = previous
        normalized.append({k: row[k] for k in ("kind", "at_ns", "pid", "tid", "start_ticks")} | {"seq": i})
    require(not live and len(closed) == len(confirmations), "TASK_OPEN")

    # An exit confirmation can corroborate an identified task. It never fills
    # a missing create/exit record or changes the producer's sequence numbers.
    for raw in confirmations:
        check = _record(raw, ("window", "pid", "tid", "start_ticks", "live_ns", "exited_ns"))
        key = _task(check)
        require(check["window"] == window and key in closed, "TASK_EXIT_BINDING")
        created, exited = closed.pop(key)
        require(clock_ns(check["live_ns"], created) < exited and
            clock_ns(check["exited_ns"], exited) <= end, "TASK_EXIT_INTERVAL")
    return {"from_ns": begin, "until_ns": end, "task_events": normalized, "lost_events": 0}
