#!/usr/bin/env python3
"""Create temporary emulator config/rules for an isolated publisher-rule POC."""

import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
rules = json.loads((ROOT / "Library/firebase/database.rules.json").read_text())
rules["rules"]["chat_publication_poc"] = {
    ".read": False,
    ".write": False,
    "rooms": {
        "$room": {
            ".read": "auth != null && auth.uid === 'zostream-publication-publisher'",
            ".write": (
                "auth != null && auth.uid === 'zostream-publication-publisher'"
                " && newData.child('version').isNumber()"
                " && newData.child('version').val() === data.child('version').val() + 1"
                " && newData.child('commit').child('version').val() === newData.child('version').val()"
                " && newData.child('commit').child('message_id').isString()"
                " && newData.child('commit').child('event_key').isString()"
                " && newData.child('messages').child(newData.child('commit').child('message_id').val()).exists()"
                " && newData.child('events').child(newData.child('commit').child('event_key').val()).exists()"
            ),
        }
    },
}

tmp = Path("/private/tmp")
(tmp / "zostream-publication-poc-rules.json").write_text(json.dumps(rules))
config = {
    "database": {"rules": "/private/tmp/zostream-publication-poc-rules.json"},
    "emulators": {"singleProjectMode": False, "database": {"port": 9002}},
}
(tmp / "zostream-publication-poc-firebase.json").write_text(json.dumps(config))
print("Temporary rules extend the repository rules only under chat_publication_poc.")
