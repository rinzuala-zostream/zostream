#!/usr/bin/env python3
"""Native Emulator checks for restricted identity scope; demo data only."""
import json, sys, urllib.request, urllib.parse, urllib.error
from pathlib import Path
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE / 'atomic_leaf'))
import client
import restricted_identity_rules

HOST = '127.0.0.1:9014'
class DB:
    def __init__(self, uid=None): self.uid = uid
    def request(self, method, path='', value=None, etag=None):
        query = {'ns':'demo-zostream-default-rtdb'}
        if self.uid: query['auth_variable_override'] = json.dumps({'uid':self.uid})
        data = None if method == 'GET' else json.dumps(value, separators=(',',':')).encode()
        headers={'Authorization':'Bearer owner','Content-Type':'application/json'}
        if etag is not None: headers['If-Match']=etag
        if method == 'GET': headers['X-Firebase-ETag']='true'
        req = urllib.request.Request('http://'+HOST+'/'+path+'.json?'+urllib.parse.urlencode(query), data=data, headers=headers, method=method)
        try:
            with urllib.request.urlopen(req, timeout=10) as response: return response.status, response.read(), response.headers
        except urllib.error.HTTPError as error: return error.code, error.read(), error.headers
    def patch(self, value): return self.request('PATCH','',value)[0]
    def get(self, path):
        status, raw, _ = self.request('GET', path)
        assert status == 200, (path, status, raw)
        return json.loads(raw)
owner = DB()
assert owner.request('PUT', '.settings/rules', json.loads((HERE/'restricted_identity_artifacts/database.rules.json').read_text()))[0] == 200
room = 'restricted-proof'
prefix = 'chat_v1/rooms/'+room
c = client.cap(room)
pub = c['publisher']
stamp = client.now()
owner.patch({prefix+'/state': {'active':True,'can_send':True,'room_type':'global','publication_version':0,'sync_cursor':1,'unread_event_cursor':0,'change_event_cursor':0}, prefix+'/publication': {'version':0,'cursor':1,'message_id':'1','unread_seq':0,'change_seq':0}, prefix+'/publication_lease': {'owner':'none','fence':0,'expires_at':0}, prefix+'/members/alice': {'active':True,'can_send':True}, 'chat_v1/access/alice/sess': {'expires_at':stamp+3600000,'revoked':False}, 'chat_v1/last_cursor':stamp*1000, 'chat_v1/publication_capabilities/'+pub: c, 'chat_v1/publication_capabilities/coord-'+pub: client.cap(room, scope='lease'), 'chat_v1/publication_capabilities/id-'+pub: client.cap(room, scope='allocate')})

def deny(db, method, path, value=None):
    status, _, _ = db.request(method, path, value)
    assert status == 401, (method, path, status)

publisher = DB(pub)
coordinator = DB('coord-'+pub)
allocator = DB('id-'+pub)

# A real complete publication is accepted only through the scoped publisher
# after the scoped coordinator acquired the Firebase lease.
lease_path = prefix+'/publication_lease'
status, raw, headers = coordinator.request('GET', lease_path)
assert status == 200
old_lease = json.loads(raw)
lease_value = {'owner':pub, 'fence':old_lease['fence']+1, 'expires_at':client.now()+5000}
assert coordinator.request('PUT', lease_path, lease_value, headers.get('ETag'))[0] == 200
control = owner.get(prefix+'/publication')
publication = client.build(control, lease_value, room=room, message_id=1001)
assert publisher.patch(publication) == 200
bundle_before = owner.get('chat_v1/rooms/'+room)
# A durable revocation marker invalidates both stale publication and lease
# renewal, even if an independent Admin worker recreates the access lease.
assert owner.patch({'chat_v1/session_revocations/alice/sess': {'revoked_at': client.now(), 'reason': 'logout'}}) == 200
assert publisher.patch(publication) == 401
assert coordinator.request('PUT', lease_path, lease_value)[0] == 401
assert owner.patch({'chat_v1/access/alice/sess': {'expires_at': client.now()+3600000, 'revoked': False}}) == 200
assert publisher.request('DELETE', 'chat_v1/session_revocations/alice/sess')[0] == 401
assert coordinator.request('DELETE', 'chat_v1/session_revocations/alice/sess')[0] == 401
assert allocator.request('DELETE', 'chat_v1/session_revocations/alice/sess')[0] == 401
assert owner.get('chat_v1/rooms/'+room) == bundle_before
deny(publisher, 'PUT', 'chat_v1/publication_capabilities/'+pub, {**c, 'expires_at': client.now()+100000})
deny(publisher, 'PUT', 'chat_v1/publication_capabilities/other', c)
deny(publisher, 'PUT', 'qr_sessions/forged', {'status': 'paid'})
deny(publisher, 'PUT', 'analytics/forged', {'value': 1})
deny(publisher, 'PUT', 'devices/forged', {'status': 'active'})
deny(coordinator, 'PUT', 'chat_v1/publication_capabilities/'+pub, c)
deny(allocator, 'PUT', 'chat_v1/publication_capabilities/'+pub, c)
deny(publisher, 'PUT', 'chat_v1/last_cursor', client.now()*1000)
deny(coordinator, 'PUT', 'chat_v1/last_cursor', client.now()*1000)
deny(publisher, 'PUT', 'chat_v1/rooms/other/messages/1', {'id':'1'})
deny(coordinator, 'PUT', 'chat_v1/rooms/'+room+'/messages/1', {'id':'1'})
deny(allocator, 'PUT', 'chat_v1/rooms/'+room+'/messages/1', {'id':'1'})
print(json.dumps({'all_passed': True, 'cases': 20, 'valid_publication': True, 'tombstone_protected': True, 'native_emulator': HOST, 'rules': str(HERE/'restricted_identity_artifacts/database.rules.json')}))
