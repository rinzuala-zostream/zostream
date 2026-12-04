#!/usr/bin/env python3
"""Reproduce an expired Redis lease and delayed RTDB write through HTTP."""

import concurrent.futures
import json
import time
import uuid
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request, urlopen

BASE = "http://127.0.0.1:18080"
PROXY = "http://127.0.0.1:9000"
EMULATOR = "http://127.0.0.1:9001"
NAMESPACE = "demo-zostream-default-rtdb"


def send(request_id, body):
    payload = json.dumps({"room_id": "global", "request_id": request_id, "body": body}).encode()
    request = Request(f"{BASE}/api/v2/chat/rooms/global/messages", data=payload, headers={
        "Authorization": "Bearer token-alice", "Device-Token": "device-alice",
        "X-Chat-Protocol": "rtdb-2", "Content-Type": "application/json",
    }, method="POST")
    try:
        with urlopen(request, timeout=30) as response:
            return response.status, json.loads(response.read())
    except HTTPError as error:
        return error.code, json.loads(error.read())


def read_rtdb(path):
    url = f"{EMULATOR}/{path}.json?{urlencode({'ns': NAMESPACE})}"
    request = Request(url, headers={"Authorization": "Bearer owner"})
    with urlopen(request, timeout=10) as response:
        return json.loads(response.read())


def main():
    baseline_state = read_rtdb("chat_v1/rooms/global/state") or {}
    baseline_events = read_rtdb("chat_v1/rooms/global/unread_events") or {}
    baseline_event_cursor = int(baseline_state.get("unread_event_cursor", 0))
    request_a, request_b = str(uuid.uuid4()), str(uuid.uuid4())
    executor = concurrent.futures.ThreadPoolExecutor(max_workers=1)
    delayed = executor.submit(send, request_a, "__hold_publication__ stale-A")
    with urlopen(f"{PROXY}/__poc/wait", timeout=25) as response:
        if response.status != 200:
            raise RuntimeError("proxy did not capture worker A's outgoing RTDB publication")

    # The test server is configured with CHAT_ROOM_LOCK_TTL_SECONDS=2.
    time.sleep(2.5)
    status_b, result_b = send(request_b, "newer-B")
    if status_b != 201 or not result_b.get("success"):
        raise AssertionError(f"worker B did not publish after A's lease expired: {status_b}, {result_b}")
    id_b = str(result_b["data"]["id"])

    request = Request(f"{PROXY}/__poc/release", data=b"", method="POST")
    with urlopen(request, timeout=5):
        pass
    status_a, result_a = delayed.result(timeout=30)
    executor.shutdown(wait=True)
    if status_a != 201 or not result_a.get("success"):
        raise AssertionError(f"stale worker A failed to resume: {status_a}, {result_a}")
    id_a = str(result_a["data"]["id"])

    state = read_rtdb("chat_v1/rooms/global/state")
    last_message_id = read_rtdb("chat_v1/rooms/global/last_message_id")
    message_a = read_rtdb(f"chat_v1/rooms/global/messages/{id_a}")
    message_b = read_rtdb(f"chat_v1/rooms/global/messages/{id_b}")
    event_rows = read_rtdb("chat_v1/rooms/global/unread_events") or {}
    new_event_rows = {key: value for key, value in event_rows.items() if key not in baseline_events}
    map_a = read_rtdb(f"chat_v1/room_requests/global/alice/{request_a}")
    map_b = read_rtdb(f"chat_v1/room_requests/global/alice/{request_b}")
    membership = read_rtdb("chat_v1/rooms/global/members/alice")

    observed = {
        "worker_a_message_id": id_a,
        "worker_b_message_id": id_b,
        "both_canonical_messages_exist": bool(message_a and message_b),
        "last_message_id_after_stale_a": last_message_id,
        "room_sync_cursor_after_stale_a": state.get("sync_cursor"),
        "unread_event_cursor": state.get("unread_event_cursor"),
        "new_unread_event_rows_for_two_sends": len(new_event_rows),
        "new_unread_event_message_ids": [row.get("message_id") for row in new_event_rows.values()],
        "idempotency_mapping_a": map_a,
        "idempotency_mapping_b": map_b,
        "alice_membership_still_active": (membership or {}).get("active") is True,
    }
    print(json.dumps(observed, indent=2))

    if not observed["both_canonical_messages_exist"] or map_a != id_a or map_b != id_b:
        raise AssertionError(f"unexpected canonical/idempotency outcome: {observed}")
    if observed["last_message_id_after_stale_a"] != id_a:
        raise AssertionError(f"expected stale A to overwrite last_message_id: {observed}")
    if observed["room_sync_cursor_after_stale_a"] != int(id_a):
        raise AssertionError(f"expected room sync cursor regression to A: {observed}")
    if observed["unread_event_cursor"] != baseline_event_cursor + 1 or observed["new_unread_event_rows_for_two_sends"] != 1:
        raise AssertionError(f"expected same-sequence unread event overwrite from two sends: {observed}")


if __name__ == "__main__":
    main()
