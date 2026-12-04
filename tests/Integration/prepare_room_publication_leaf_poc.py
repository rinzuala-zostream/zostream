#!/usr/bin/env python3
"""Build an isolated emulator fixture with leaf-scoped Rules and fencing."""

import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
rules = json.loads((ROOT / "Library/firebase/database.rules.json").read_text())
room_path = "root.child('chat_publication_leaf_poc/rooms').child($room)"
lease = f"{room_path}.child('lease')"
actor = "newData.child('sender_id').val()"
session = "newData.child('session_id').val()"
member = f"{room_path}.child('members').child({actor})"
lease_ok = (
    f"{lease}.child('expires_at').val() > now"
    f" && {lease}.child('fence').val() === newData.child('publication_fence').val()"
)
actor_ok = (
    f"{member}.child('active').val() === true"
    f" && {member}.child('can_send').val() === true"
    f" && !{room_path}.child('blocked').child({actor}).exists()"
    f" && {room_path}.child('state/active').val() === true"
    f" && (!{room_path}.child('state/expires_at').exists()"
    f" || {room_path}.child('state/expires_at').val() > now"
    f" || {room_path}.child('state/watch_active').val() === true)"
    f" && root.child('chat_publication_leaf_poc/access').child({actor}).child({session}).child('expires_at').val() > now"
)
publisher = "auth != null && auth.uid === 'chat-room-publisher-alice-sess'"
rules["rules"]["chat_publication_leaf_poc"] = {
    ".read": False,
    ".write": False,
    "rooms": {
        "$room": {
            ".read": False,
            ".write": False,
            "lease": {
                ".read": "auth != null && auth.uid === 'chat-room-coordinator'",
                ".write": (
                    "auth != null && auth.uid === 'chat-room-coordinator'"
                    " && newData.child('fence').isNumber()"
                    " && newData.child('fence').val() === data.child('fence').val() + 1"
                    " && newData.child('expires_at').isNumber()"
                    " && newData.child('expires_at').val() > now"
                ),
            },
            "state": {".read": False, ".write": False},
            "members": {"$uid": {".read": False, ".write": False}},
            "blocked": {"$uid": {".read": False, ".write": False}},
            "messages": {
                "$messageId": {
                    ".read": False,
                    ".write": (
                        f"{publisher} && !data.exists() && newData.exists()"
                        f" && {actor} === 'alice' && {session} === 'sess'"
                        f" && newData.child('id').val() === $messageId"
                        f" && newData.child('kind').val() === 'message'"
                        f" && {lease_ok} && {actor_ok}"
                        f" && root.child('chat_publication_leaf_poc/rooms').child($room)"
                        ".child('requests').child(newData.child('sender_id').val())"
                        ".child(newData.child('client_op_id').val()).exists()"
                        f" && root.child('chat_publication_leaf_poc/rooms').child($room)"
                        ".child('requests').child(newData.child('sender_id').val())"
                        ".child(newData.child('client_op_id').val()).child('message_id').val() === $messageId"
                    ),
                    ".validate": (
                        "newData.hasChildren(['id','kind','sender_id','session_id','client_op_id','body','cursor','publication_fence'])"
                        " && newData.child('body').isString() && newData.child('body').val().length > 0"
                        " && newData.child('cursor').isNumber()"
                    ),
                    ".indexOn": ["cursor"],
                }
            },
            "requests": {
                "$uid": {
                    "$requestId": {
                        ".read": "auth != null && auth.uid === 'chat-room-publisher-alice-sess'",
                        ".write": (
                            "auth != null && auth.uid === 'chat-room-publisher-alice-sess'"
                            " && !data.exists() && newData.exists()"
                            " && $uid === 'alice' && newData.child('actor_uid').val() === 'alice'"
                            " && newData.child('session_id').val() === 'sess'"
                            " && newData.child('request_id').val() === $requestId"
                            " && newData.child('message_id').isString()"
                            " && newData.child('request_hash').isString()"
                            " && newData.child('publication_fence').val() === root.child('chat_publication_leaf_poc/rooms').child($room).child('lease/fence').val()"
                            " && root.child('chat_publication_leaf_poc/rooms').child($room).child('lease/expires_at').val() > now"
                            " && root.child('chat_publication_leaf_poc/rooms').child($room).child('members/alice/active').val() === true"
                            " && root.child('chat_publication_leaf_poc/rooms').child($room).child('members/alice/can_send').val() === true"
                            " && !root.child('chat_publication_leaf_poc/rooms').child($room).child('blocked/alice').exists()"
                            " && root.child('chat_publication_leaf_poc/rooms').child($room).child('state/active').val() === true"
                            " && root.child('chat_publication_leaf_poc/rooms').child($room).child('state/can_send').val() === true"
                            " && (!root.child('chat_publication_leaf_poc/rooms').child($room).child('state/expires_at').exists() || root.child('chat_publication_leaf_poc/rooms').child($room).child('state/expires_at').val() > now || root.child('chat_publication_leaf_poc/rooms').child($room).child('state/watch_active').val() === true)"
                            " && root.child('chat_publication_leaf_poc/access/alice/sess/expires_at').val() > now"
                        ),
                        ".validate": "newData.hasChildren(['actor_uid','request_id','message_id','request_hash','session_id','publication_fence'])",
                    }
                }
            },
            "unread_events": {
                "$eventId": {
                    ".read": False,
                    ".write": (
                        "auth != null && auth.uid === 'chat-projection-worker'"
                        " && !data.exists() && newData.exists()"
                        " && root.child('chat_publication_leaf_poc/rooms').child($room).child('messages').child($eventId).exists()"
                        " && newData.child('message_id').val() === $eventId"
                    ),
                }
            },
            "change_events": {
                "$eventId": {
                    ".read": False,
                    ".write": (
                        "auth != null && auth.uid === 'chat-projection-worker'"
                        " && !data.exists() && newData.exists()"
                        " && root.child('chat_publication_leaf_poc/rooms').child($room).child('messages').child($eventId).exists()"
                        " && newData.child('message_id').val() === $eventId"
                    ),
                }
            },
            "commits": {
                "$commitId": {
                    ".read": False,
                    ".write": (
                        "auth != null && auth.uid === 'chat-projection-worker'"
                        " && !data.exists() && newData.exists()"
                        " && root.child('chat_publication_leaf_poc/rooms').child($room).child('messages').child(newData.child('message_id').val()).exists()"
                    ),
                }
            },
            "read_state": {
                "$uid": {
                    ".read": False,
                    ".write": (
                        "auth != null && auth.uid === 'chat-read-state-writer-alice-sess'"
                        " && $uid === 'alice' && newData.child('session_id').val() === 'sess'"
                        " && newData.child('uid').val() === $uid"
                        " && root.child('chat_publication_leaf_poc/access').child($uid).child(newData.child('session_id').val()).child('expires_at').val() > now"
                        " && root.child('chat_publication_leaf_poc/rooms').child($room).child('members').child($uid).child('active').val() === true"
                        " && newData.child('cursor').val() >= data.child('cursor').val()"
                        " && newData.child('revision').val() === data.child('revision').val() + 1"
                        " && newData.child('cursor').val() <= root.child('chat_publication_leaf_poc/rooms').child($room).child('state/sync_cursor').val()"
                    ),
                }
            },
            "pins": {"$messageId": {".read": False, ".write": False}},
            "reactions": {"$messageId": {"$emoji": {"$uid": {".read": False, ".write": False}}}},
        }
    },
    "access": {"$uid": {"$session": {".read": False, ".write": False}}},
    "publisher_actors": {"$identity": {".read": False, ".write": False}},
    "read_actors": {"$identity": {".read": False, ".write": False}},
}

tmp = Path("/private/tmp")
(tmp / "zostream-room-publication-leaf-rules.json").write_text(json.dumps(rules))
config = {
    "database": {"rules": "/private/tmp/zostream-room-publication-leaf-rules.json"},
    "emulators": {"singleProjectMode": False, "database": {"host": "127.0.0.1", "port": 9003}},
}
(tmp / "zostream-room-publication-leaf-firebase.json").write_text(json.dumps(config))
print("Created temporary leaf-scoped rules fixture; no room ancestor grants write access.")
