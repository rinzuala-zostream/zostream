#!/usr/bin/env python3
"""Race two restricted PHP SDK writers for the same next room version."""

import json
import os
import subprocess
from pathlib import Path
from urllib.request import Request, urlopen

ROOT = Path(__file__).resolve().parents[2]
HOST = "http://127.0.0.1:9002"
NS = "demo-zostream-default-rtdb"
ROOM = "chat_publication_poc/rooms/concurrent"

if os.environ.get("FIREBASE_DATABASE_EMULATOR_HOST") != "127.0.0.1:9002" or \
        os.environ.get("GOOGLE_CLOUD_PROJECT") != "demo-zostream" or os.environ.get("FIREBASE_CREDENTIALS"):
    raise SystemExit("Set the pinned demo emulator variables and leave Firebase credentials unset.")

seed = {"version": 0, "commit": {"version": 0, "message_id": "seed", "event_key": "0"},
        "messages": {"seed": {"body": "seed", "version": 0}},
        "events": {"0": {"message_id": "seed", "version": 0}}}
seed_request = Request(f"{HOST}/{ROOM}.json?ns={NS}", data=json.dumps(seed).encode(),
                       headers={"Authorization": "Bearer owner", "Content-Type": "application/json"}, method="PUT")
with urlopen(seed_request, timeout=10):
    pass

workers = [subprocess.Popen(["php", str(ROOT / "tests/Integration/firebase_conditional_publisher_worker.php"), name],
                            env=os.environ.copy(), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
           for name in ("race-c", "race-d")]
codes = [worker.wait(timeout=30) for worker in workers]
if sorted(codes) != [0, 3]:
    raise AssertionError(f"expected one successful and one rule-rejected update; exit codes were {codes}")

read_request = Request(f"{HOST}/{ROOM}.json?ns={NS}", headers={"Authorization": "Bearer owner"})
with urlopen(read_request, timeout=10) as response:
    current = json.loads(response.read())
winner = set(current.get("messages", {})) & {"race-c", "race-d"}
events = current.get("events", {})
event = events[1] if isinstance(events, list) else events.get("1", {})
if current.get("version") != 1 or len(winner) != 1 or current.get("commit", {}).get("message_id") not in winner:
    raise AssertionError(f"concurrent conditional state was inconsistent: {current}")
print(json.dumps({"workers": 2, "accepted": 1, "rejected": 1, "winner": next(iter(winner)),
                  "version": current["version"], "event_message_id": event.get("message_id")}, indent=2))

delete_request = Request(f"{HOST}/{ROOM}.json?ns={NS}", data=b"", method="DELETE",
                         headers={"Authorization": "Bearer owner"})
with urlopen(delete_request, timeout=10):
    pass
