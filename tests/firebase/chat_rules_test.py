"""Exercise the real RTDB rules against a local, disposable database emulator.

Start the emulator on 127.0.0.1:19090, then run python3 tests/firebase/chat_rules_test.py.
This script only contacts localhost and refuses a non-demo namespace.
"""
import base64
import json
import threading
import time
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request, urlopen

BASE = 'http://127.0.0.1:9000'
NS = 'demo-zostream-chat'


def request(method, path, value=None, token='owner'):
    args = {'ns': NS}
    headers = {'Content-Type': 'application/json'}
    if token == 'owner':
        headers['Authorization'] = 'Bearer owner'
    elif token:
        args['auth'] = token
    data = json.dumps(value).encode() if value is not None else None
    req = Request(BASE + '/' + path + '.json?' + urlencode(args), data=data, headers=headers, method=method)
    try:
        with urlopen(req, timeout=10) as response:
            return response.status, json.load(response)
    except HTTPError as error:
        return error.code, error.read().decode()


def ordered_query(path, params, token='owner'):
    args = {'ns': NS, **params}
    headers = {'Content-Type': 'application/json'}
    if token == 'owner':
        headers['Authorization'] = 'Bearer owner'
    elif token:
        args['auth'] = token
    req = Request(BASE + '/' + path + '.json?' + urlencode(args), headers=headers)
    with urlopen(req, timeout=10) as response:
        return json.load(response)


def jwt(uid, session='s', name=None, admin=False):
    def encode(value):
        return base64.urlsafe_b64encode(json.dumps(value).encode()).rstrip(b'=').decode()
    now = int(time.time())
    return encode({'alg': 'none', 'typ': 'JWT'}) + '.' + encode({
        'sub': uid, 'user_id': uid, 'aud': NS, 'iss': 'https://securetoken.google.com/' + NS,
        'iat': now, 'exp': now + 3600, 'auth_time': now,
        'firebase': {'sign_in_provider': 'custom'}, 'chat_session': session,
        'chat_name': name or uid.title(), 'chat_admin': admin,
    }) + '.'


def check(method, path, expected, value=None, token=None):
    status, response = request(method, path, value, token)
    assert status == expected, (method, path, expected, status, response)


def wait_for_subscription_cancel(path, token, ready, cancelled):
    req = Request(BASE + '/' + path + '.json?' + urlencode({'ns': NS, 'auth': token}),
                  headers={'Accept': 'text/event-stream'})
    with urlopen(req, timeout=8) as response:
        event = ''
        for raw in response:
            line = raw.decode().strip()
            if line.startswith('event: '):
                event = line[7:]
            if line == '' and event:
                ready.set()
                if event == 'cancel':
                    cancelled.set()
                    return
                event = ''


rules = json.loads((Path(__file__).resolve().parents[2] / 'Library/firebase/database.rules.json').read_text())
status, response = request('PUT', '.settings/rules', rules)
assert status == 200, response
now = int(time.time() * 1000)
rooms = {
    'global': {'state': {'active': True}, 'members': {'alice': {'active': True}, 'bob': {'active': True}},
               'messages': {'1': {'id': '1', 'cursor': 1}},
               'change_events': {'00000000000000000001': {'cursor': 1, 'sequence': 1, 'message_id': '1', 'kind': 'created'}},
               'unread_events': {'00000000000000000001': {'cursor': 1, 'message_id': '1', 'sender_id': 'bob', 'kind': 'created'}}},
    'private': {'state': {'active': True, 'room_type': 'invite'}, 'members': {'alice': {'active': True}},
                'unread_events': {'00000000000000000001': {'cursor': 1}}},
    'watch': {'state': {'active': True, 'room_type': 'invite', 'expires_at': now - 1, 'watch_active': True},
              'members': {'alice': {'active': True}}, 'unread_events': {'00000000000000000001': {'cursor': 1}}},
    'closed': {'state': {'active': False}, 'members': {'alice': {'active': True}}, 'unread_events': {'1': {'cursor': 1}}},
    'expired': {'state': {'active': True, 'room_type': 'invite', 'expires_at': now - 1},
                'members': {'alice': {'active': True}}, 'unread_events': {'1': {'cursor': 1}}},
    'blocked': {'state': {'active': True}, 'members': {'alice': {'active': True}},
                'blocked': {'alice': {'blocked_by': 'moderator'}}, 'unread_events': {'1': {'cursor': 1}}},
    'removed': {'state': {'active': True}, 'members': {'alice': {'active': False}}, 'unread_events': {'1': {'cursor': 1}}},
}
seed = {'chat_v1': {
    'access': {'alice': {'s': {'expires_at': now + 90000}}, 'bob': {'s': {'expires_at': now + 90000}},
               'eve': {'s': {'expires_at': now + 90000}}, 'moderator': {'s': {'expires_at': now + 90000}}},
    'rooms': rooms,
    'unread_state': {'alice': {'global': {'room_id': 'global', 'unread_count': 1, 'revision': 1}},
                     'bob': {'global': {'room_id': 'global', 'unread_count': 0, 'revision': 1}}},
    # This projection must stay body-free: only authorized room IDs and cursors.
    'user_rooms': {'alice': {'global': True}},
}}
assert request('PUT', '', seed)[0] == 200
alice, bob, eve = jwt('alice'), jwt('bob'), jwt('eve')
# A public path and protected path establish that the loaded rules are active,
# not the emulator's default unrestricted policy.
check('GET', 'warning', 200, token=None)
check('GET', 'chat_v1', 401, token=None)
check('GET', 'chat_v1/rooms/global', 401, token=alice)
check('GET', 'chat_v1/rooms/global/unread_events', 200, token=alice)
check('GET', 'chat_v1/rooms/global/change_events', 200, token=alice)
check('GET', 'chat_v1/rooms/global/unread_events', 200, token=alice)
check('GET', 'chat_v1/rooms/global/messages', 200, token=alice)
check('GET', 'chat_v1/unread_state/alice/global', 200, token=alice)
check('GET', 'chat_v1/rooms/global/unread_events', 401, token=eve)
check('GET', 'chat_v1/rooms/global/change_events', 401, token=eve)
check('GET', 'chat_v1/unread_state/alice/global', 401, token=bob)
status, projection = request('GET', 'chat_v1/user_rooms/alice', token=alice)
assert status == 200 and projection == {'global': True}, projection
check('GET', 'chat_v1/user_rooms/alice', 401, token=bob)
check('GET', 'chat_v1/user_rooms/alice/global', 200, token=alice)
check('GET', 'chat_v1/rooms/private/unread_events', 200, token=alice)
check('GET', 'chat_v1/rooms/private/unread_events', 401, token=bob)
check('GET', 'chat_v1/rooms/watch/unread_events', 200, token=alice)
check('GET', 'chat_v1/rooms/closed/unread_events', 401, token=alice)
check('GET', 'chat_v1/rooms/expired/unread_events', 401, token=alice)
check('GET', 'chat_v1/rooms/blocked/unread_events', 401, token=alice)
check('GET', 'chat_v1/rooms/removed/unread_events', 401, token=alice)
check('GET', 'chat_v1/rooms/private/unread_events', 401, token=None)
check('GET', 'chat_v1/rooms/global/unread_events', 401, token=jwt('alice', 'missing'))
check('GET', 'chat_v1/rooms/global/unread_events', 401, token=jwt('alice', 'expired'))
check('GET', 'chat_v1/unread_state/alice/global', 401, token=jwt('alice', 'missing'))

# Existing subscriptions are expected to be canceled when the rules' live
# membership dependency is revoked, rather than merely blocking the next read.
ready, cancelled = threading.Event(), threading.Event()
subscription = threading.Thread(target=wait_for_subscription_cancel,
    args=('chat_v1/rooms/global/unread_events', alice, ready, cancelled), daemon=True)
subscription.start()
assert ready.wait(5), 'RTDB subscription did not send its initial authorized value'
request('PUT', 'chat_v1/rooms/global/members/alice/active', False)
assert cancelled.wait(5), 'RTDB did not cancel the active listener after membership revocation'
request('PUT', 'chat_v1/rooms/global/members/alice/active', True)
check('PUT', 'chat_v1/rooms/global/unread_events/2', 401, {'cursor': 2}, alice)
check('PUT', 'chat_v1/rooms/global/change_events/2', 401, {'cursor': 2}, alice)
check('PUT', 'chat_v1/unread_state/alice/global', 401, {'unread_count': 99}, alice)
check('PUT', 'chat_v1/user_rooms/alice', 401, {'global': {}}, alice)
check('GET', 'chat_v1/user_messages/alice/global', 401)
check('GET', 'chat_v1/user_messages/alice/global', 401, token=alice)
check('GET', 'chat_v1/user_messages/alice/global', 401, token=bob)
check('GET', 'chat_v1/user_messages/eve/global', 401, token=eve)
check('GET', 'chat_v1/rooms/global/messages', 200, token=alice)
check('GET', 'chat_v1/user_sync_events/alice/global', 401, token=alice)
check('GET', 'chat_v1/user_account_events/alice', 401, token=alice)
check('GET', 'chat_v1/rooms/global/messages', 401, token=eve)
check('GET', 'chat_v1/rooms/global/messages', 401, token=jwt('alice', 'revoked'))
check('GET', 'chat_v1/user_messages/alice/global', 401, token=jwt('alice', 'revoked'))
check('PUT', 'chat_v1/rooms/global/messages/2', 401, {'body': 'bypass'}, alice)
check('PUT', 'chat_v1/rooms/global/members/eve', 401, {'active': True}, alice)
check('PUT', 'chat_v1/access/alice/s', 401, {'expires_at': now + 9999999}, alice)
request('PUT', 'chat_v1/rooms/global/members/alice/active', False)
check('GET', 'chat_v1/user_messages/alice/global', 401, token=alice)
check('GET', 'chat_v1/rooms/global/messages', 401, token=alice)
request('PUT', 'chat_v1/rooms/global/members/alice/active', True)
request('PUT', 'chat_v1/rooms/global/state/expires_at', now - 1)
check('GET', 'chat_v1/user_messages/alice/global', 401, token=alice)
check('GET', 'chat_v1/rooms/global/messages', 401, token=alice)
request('DELETE', 'chat_v1/rooms/global/state/expires_at')
request('PUT', 'chat_v1/access/alice/s/expires_at', now - 1)
check('GET', 'chat_v1/user_messages/alice/global', 401, token=alice)
check('GET', 'chat_v1/rooms/global/messages', 401, token=alice)
check('GET', 'chat_v1/rooms/global/unread_events', 401, token=alice)
request('PUT', 'chat_v1/access/alice/s/expires_at', now + 90000)
check('GET', 'chat_v1/rooms/global/unread_events', 200, token=alice)
request('DELETE', 'chat_v1/access/alice/s')
check('GET', 'chat_v1/rooms/global/unread_events', 401, token=alice)

# Exercise the same RTDB multi-location publication primitive as the service:
# message, body-free event, and sequence watermark commit together.
atomic = {
    'chat_v1/rooms/global/messages/2': {'id': '2', 'cursor': 2, 'body': 'emulator-only'},
    'chat_v1/rooms/global/unread_events/00000000000000000002': {'cursor': 2, 'message_id': '2', 'sender_id': 'bob', 'kind': 'created'},
    'chat_v1/rooms/global/state/unread_event_cursor': 2,
}
status, response = request('PATCH', '', atomic)
assert status == 200, response
for path, expected in atomic.items():
    status, actual = request('GET', path.removesuffix('/' + path.split('/')[-1]) + '/' + path.split('/')[-1], token='owner')
    assert status == 200 and actual == expected, (path, status, actual)

# Invalid Firebase child keys reject the whole multi-path update; no watermark
# or event from the attempted publication may be left behind.
failed = {
    'chat_v1/rooms/global/messages/3': {'id': '3', 'body': 'must-not-commit'},
    'chat_v1/rooms/global/unread_events/00000000000000000003': {'cursor': 3, 'message_id': '3', 'kind': 'created'},
    'chat_v1/rooms/global/state/unread_event_cursor': 3,
    'chat_v1/rooms/global/messages/invalid.key': {'body': 'invalid child key'},
}
status, _ = request('PATCH', '', failed)
assert status >= 400, ('invalid publication unexpectedly succeeded', status)
assert request('GET', 'chat_v1/rooms/global/state/unread_event_cursor', token='owner')[1] == 2
assert request('GET', 'chat_v1/rooms/global/unread_events/00000000000000000003', token='owner')[1] is None

# More than the listener's 500-row bound yields a truncated window whose first
# cursor exposes a gap; the client gap reducer requests an authoritative summary.
backlog = {
    f"chat_v1/rooms/global/unread_events/{cursor:020d}": {
        'cursor': cursor, 'message_id': str(cursor), 'sender_id': 'bob', 'kind': 'created'
    }
    for cursor in range(1, 601)
}
assert request('PATCH', '', backlog)[0] == 200
window = ordered_query('chat_v1/rooms/global/unread_events', {
    'orderBy': json.dumps('cursor'), 'startAt': 1, 'limitToLast': 500
})
assert len(window) == 500 and min(row['cursor'] for row in window.values()) == 101
print('RTDB rules: repository rules enforced; authorization, listener cancellation, atomic publication, and >500-event gap window passed')
