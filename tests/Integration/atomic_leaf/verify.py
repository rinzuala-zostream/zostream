#!/usr/bin/env python3
"""Execute adversarial proof against native demo emulator; HTTP 401 is required for denials."""
import concurrent.futures,copy,hashlib,json,time,uuid
from pathlib import Path
from client import DB,seed,lease,cap,build,now,key
import rules
owner=DB();results=[];counter=0
status,error,_=owner.request('PUT','.settings/rules',rules.build());assert status==200,error
assert owner.get('.settings/rules')==rules.build(), 'Emulator is not enforcing the exact fixture'
def fresh():
 global counter
 counter+=1;room=f'proof-{counter}-{uuid.uuid4().hex[:6]}'
 r=seed(owner,room);out,l=lease(owner,room);assert out[0]==200,out
 return room,r,l,build(owner.get(r+'/publication'),l,room=room)
def snapshot(room):return {p:owner.get(p) for p in [f'chat_v1/rooms/{room}',f'chat_v1/room_requests/{room}',f'chat_v1/request_commits/{room}',f'chat_v1/publication_outbox/{room}',f'chat_v1/room_message_index/{room}']}
def reject(label,mutate=lambda p,r,room,l:None,prepare=None,identity=None):
 room,r,l,patch=fresh()
 if prepare:prepare(room,r,l)
 mutate(patch,r,room,l);before=snapshot(room)
 principal=identity(room) if identity else cap(room)['publisher']
 code,body,_=DB(principal).request('PATCH','',patch)
 assert code==401,(label,code,body)
 assert snapshot(room)==before,(label,'partial changes or regressed metadata')
 results.append({'case':label,'status':code,'atomic_state_unchanged':True})
# The proposed parent snapshot is genuinely merged, including separately authorized siblings.
probe=DB('probe');prefix='atomic_sibling_probe/rooms/'+uuid.uuid4().hex
assert probe.patch({prefix+'/messages/1':{'id':'1'},prefix+'/mapping/1':'1'})==200
assert probe.patch({prefix+'/messages/2':{'id':'2'}})==401
results.append({'case':'proposed_sibling_snapshot_probe','complete_status':200,'incomplete_status':401})
room,r,l,p=fresh();assert DB(cap(room)['publisher']).patch(p)==200
assert owner.get(r+'/messages/1001')['body']=='synthetic publication'
assert owner.get(f'chat_v1/request_commits/{room}/alice/op-1')['message_id']=='1001'
assert owner.get(r+'/state/unread_event_cursor')==1 and owner.get(r+'/state/change_event_cursor')==1
results.append({'case':'complete_atomic_publication','status':200,'paths':len(p)})
# Every required field/record is tested independently. No generic-event shortcut.
for name,find in [('unread_index',lambda path:'/room_message_index/' in path),('message',lambda path:'/messages/' in path),('idempotency_mapping',lambda path:'/room_requests/' in path),('request_digest_commit',lambda path:'/request_commits/' in path),('unread_event',lambda path:'/unread_events/' in path),('change_event',lambda path:'/change_events/' in path),('outbox',lambda path:'/publication_outbox/' in path),('publication_control',lambda path:path.endswith('/publication')),('publication_sequence',lambda path:path.endswith('/state/publication_version')),('latest_watermark',lambda path:path.endswith('/last_message_id')),('sync_watermark',lambda path:path.endswith('/state/sync_cursor')),('unread_sequence',lambda path:path.endswith('/state/unread_event_cursor')),('change_sequence',lambda path:path.endswith('/state/change_event_cursor'))]:
 reject('missing_'+name,lambda p,r,room,l,f=find:p.pop(next(path for path in p if f(path))))
reject('incorrect_sequence',lambda p,r,room,l:p[r+'/publication'].__setitem__('version',9))
reject('incorrect_unread_event_sequence',lambda p,r,room,l:p[r+'/unread_events/'+key(1)].__setitem__('cursor',99))
reject('incorrect_change_event_sequence',lambda p,r,room,l:p[r+'/change_events/'+key(1001)].__setitem__('sequence',99))
reject('sync_watermark_regression',lambda p,r,room,l:p.__setitem__(r+'/state/sync_cursor',0))
reject('latest_watermark_regression',lambda p,r,room,l:p.__setitem__(r+'/last_message_id','0'))
reject('stale_expected_version',lambda p,r,room,l:p[r+'/publication'].__setitem__('expected_version',-1))
reject('stale_fence',lambda p,r,room,l:p[r+'/publication'].__setitem__('fence',l['fence']-1))
reject('incorrect_message_identity',lambda p,r,room,l:p[r+'/messages/1001'].__setitem__('id','other'))
reject('incorrect_event_identity',lambda p,r,room,l:p[r+'/change_events/'+key(1001)].__setitem__('message_id','other'))
reject('incorrect_request_digest',lambda p,r,room,l:p[r+'/messages/1001'].__setitem__('request_hash','f'*64))
reject('incorrect_event_key_padding',lambda p,r,room,l:(p[r+'/publication'].__setitem__('unread_key','1'+key(1)[1:]),p.__setitem__(r+'/unread_events/'+'1'+key(1)[1:],p.pop(r+'/unread_events/'+key(1)))))
reject('historical_message_modification',lambda p,r,room,l:p.__setitem__(r+'/messages/1/body','tampered'))
reject('historical_message_deletion',lambda p,r,room,l:p.__setitem__(r+'/messages/1',None))
reject('historical_event_modification',lambda p,r,room,l:p.__setitem__(r+'/unread_events/old/message_id','tampered'))
reject('historical_event_deletion',lambda p,r,room,l:p.__setitem__(r+'/change_events/old',None))
def replace_messages(p,r,room,l):p[r+'/messages']={'1001':p.pop(r+'/messages/1001')}
reject('replace_message_collection',replace_messages)
reject('membership_restoration',lambda p,r,room,l:p.__setitem__(r+'/members/bob/active',True))
reject('unauthorized_block_removal',lambda p,r,room,l:p.__setitem__(r+'/blocked/bob',None))
reject('self_unblock_and_publish',lambda p,r,room,l:p.__setitem__(r+'/blocked/alice',None),prepare=lambda room,r,l:owner.set(r+'/blocked/alice',{'by':'moderator'}))
reject('unexpected_room_path',lambda p,r,room,l:p.__setitem__(r+'/unexpected/value','bad'))
reject('unexpected_message_field',lambda p,r,room,l:p[r+'/messages/1001'].__setitem__('unexpected','bad'))
reject('new_message_priority',lambda p,r,room,l:p[r+'/messages/1001'].__setitem__('.priority',123))
reject('publisher_cannot_modify_allocator',lambda p,r,room,l:p.__setitem__('chat_v1/last_cursor',now()*1000))
reject('extra_unrelated_message',lambda p,r,room,l:p.__setitem__(r+'/messages/1002',{**p[r+'/messages/1001'],'id':'1002','cursor':1002,'revision':1002}))
reject('extra_unrelated_outbox',lambda p,r,room,l:p.__setitem__(f'chat_v1/publication_outbox/{room}/1002',{**p[f'chat_v1/publication_outbox/{room}/1001'],'message_id':'1002'}))
reject('extra_unrelated_request_commit',lambda p,r,room,l:p.__setitem__(f'chat_v1/request_commits/{room}/alice/other',{**p[f'chat_v1/request_commits/{room}/alice/op-1'],'request_id':'other'}))
reject('historical_index_deletion',lambda p,r,room,l:p.__setitem__(f'chat_v1/room_message_index/{room}/'+key(1),None))
reject('extra_unrelated_index',lambda p,r,room,l:p.__setitem__(f'chat_v1/room_message_index/{room}/'+key(1002),{'sender_id':'alice','deleted':False}))
reject('historical_unread_event_deletion',lambda p,r,room,l:p.__setitem__(r+'/unread_events/old',None))
reject('historical_change_event_modification',lambda p,r,room,l:p.__setitem__(r+'/change_events/old/message_id','bad'))
reject('existing_request_mapping_deletion',lambda p,r,room,l:p.__setitem__(f'chat_v1/room_requests/{room}/alice/old',None),prepare=lambda room,r,l:owner.set(f'chat_v1/room_requests/{room}/alice/old','1'))
reject('existing_outbox_deletion',lambda p,r,room,l:p.__setitem__(f'chat_v1/publication_outbox/{room}/1',None),prepare=lambda room,r,l:owner.set(f'chat_v1/publication_outbox/{room}/1',{'status':'pending','message_id':'1'}))
reject('existing_outbox_modification',lambda p,r,room,l:p.__setitem__(f'chat_v1/publication_outbox/{room}/1/status','sent'),prepare=lambda room,r,l:owner.set(f'chat_v1/publication_outbox/{room}/1',{'status':'pending','message_id':'1'}))
room,r,l,p=fresh();before=snapshot(room);assert DB(unauthenticated=True).patch(p)==401 and snapshot(room)==before
results.append({'case':'truly_unauthenticated_publication','status':401,'atomic_state_unchanged':True})
reject('wrong_actor',lambda p,r,room,l:p[r+'/messages/1001'].__setitem__('sender_id','bob'))
reject('wrong_session',lambda p,r,room,l:p[r+'/messages/1001'].__setitem__('session_id','other'))
reject('wrong_operation_scope',lambda p,r,room,l:p[r+'/messages/1001'].__setitem__('kind','moderation'))
reject('wrong_worker',identity=lambda room:cap(room,'B')['publisher'])
reject('ordinary_authenticated_client',identity=lambda room:{'uid':'alice','token':{'chat_session':'sess'}})
reject('coordinator_cannot_publish',identity=lambda room:'coord-'+cap(room)['publisher'])
reject('allocator_cannot_publish',identity=lambda room:'id-'+cap(room)['publisher'])
reject('unauthenticated_capability_absent',identity=lambda room:{'uid':'unrelated'})
# Outside-room publicly writable application paths do not widen the fixture capability.
qr='poc-qr-'+uuid.uuid4().hex;owner.set('qr_sessions/'+qr,{'type':'payment','expires_at':int(time.time())+3600,'amount':1})
reject('unrelated_public_qr_mutation',lambda p,r,room,l:p.__setitem__('qr_sessions/'+qr+'/amount',100))
# Live authorization is reevaluated at commit, after lease acquisition.
for name,path,value in [('removed_member','members/alice/active',False),('deleted_membership','members/alice',None),('cannot_send','members/alice/can_send',False),('member_banned','members/alice/banned',True),('banned_user','banned/alice',{'by':'moderator'}),('blocked_user','blocked/alice',{'by':'moderator'}),('closed_room','state/active',False),('room_send_disabled','state/can_send',False),('expired_private','state/expires_at',now()-1)]:
 reject(name,prepare=lambda room,r,l,path=path,value=value:owner.set(r+'/'+path,value))
reject('session_revoked',prepare=lambda room,r,l:owner.set('chat_v1/access/alice/sess/revoked',True))
# Restore shared access before each following independent authorization case.
owner.set('chat_v1/access/alice/sess/revoked',False)
reject('session_expired',prepare=lambda room,r,l:owner.set('chat_v1/access/alice/sess/expires_at',now()-1))
owner.set('chat_v1/access/alice/sess/expires_at',now()+3600000)
reject('capability_revoked',prepare=lambda room,r,l:owner.set('poc_control/capabilities/'+cap(room)['publisher'],None))
room,r,l,p=fresh();owner.set(r+'/state/expires_at',now()-1);owner.set(r+'/state/watch_active',True)
assert DB(cap(room)['publisher']).patch(p)==200;results.append({'case':'watch_together_expiry_exception','status':200})
reject('watch_exception_does_not_bypass_session',prepare=lambda room,r,l:(owner.set(r+'/state/expires_at',now()-1),owner.set(r+'/state/watch_active',True),owner.set('chat_v1/access/alice/sess/revoked',True)))
owner.set('chat_v1/access/alice/sess/revoked',False)
# Cross-room compound write must reject atomically in both rooms.
a,ra,la,pa=fresh();b,rb,lb,pb=fresh();before=(snapshot(a),snapshot(b));assert DB(cap(a)['publisher']).patch({**pa,**pb})==401;assert (snapshot(a),snapshot(b))==before
results.append({'case':'cross_room_atomic_write','status':401,'both_rooms_unchanged':True})
# Concurrent authoritative lease CAS: exactly one winner, no Redis premise.
room,r,_,_=fresh();owner.set(r+'/publication_lease',{'owner':'none','fence':10,'expires_at':0})
attempts=[]
for worker in ['A','B']:
 d=DB('coord-'+cap(room,worker)['publisher']);status,old,tag=d.request('GET',r+'/publication_lease');assert status==200
 attempts.append((d,{'owner':cap(room,worker)['publisher'],'fence':11,'expires_at':now()+3000},tag))
with concurrent.futures.ThreadPoolExecutor(2) as pool:statuses=list(pool.map(lambda x:x[0].request('PUT',r+'/publication_lease',x[1],etag=x[2])[0],attempts))
assert statuses.count(200)==1 and all(s in [200,401,412] for s in statuses),statuses
results.append({'case':'concurrent_lease_acquisition','statuses':statuses,'winner_count':1})
# Actual expiry, takeover and stale-owner rejection, not merely a manually changed fence.
room,r,_,_=fresh();owner.set(r+'/publication_lease',{'owner':'none','fence':20,'expires_at':0});out,la=lease(owner,room,'A',250);assert out[0]==200
pa=build(owner.get(r+'/publication'),la,room=room);time.sleep(.32);before=snapshot(room);assert DB(cap(room)['publisher']).patch(pa)==401;assert snapshot(room)==before
co=DB('coord-'+cap(room)['publisher']);status,expired,tag=co.request('GET',r+'/publication_lease');assert status==200
assert co.request('PUT',r+'/publication_lease',{**expired,'expires_at':now()+2000},etag=tag)[0]==401
assert owner.get(r+'/publication_lease')==expired
results.append({'case':'expired_same_fence_renewal','status':401,'lease_unchanged':True})
out,lb=lease(owner,room,'B',2000);assert out[0]==200 and lb['fence']==22
assert DB(cap(room)['publisher']).patch(build(owner.get(r+'/publication'),lb,room=room))==401
assert DB(cap(room,'B')['publisher']).patch(build(owner.get(r+'/publication'),lb,room=room))==200
results.append({'case':'expiry_takeover_and_stale_owner','expired_rejected':True,'stale_owner_rejected':True,'new_fence':22})
# Renewal keeps fence/owner, extending a still-live authoritative lease.
room,r,_,_=fresh();owner.set(r+'/publication_lease',{'owner':'none','fence':30,'expires_at':0});out,l=lease(owner,room,duration=500);assert out[0]==200
co=DB('coord-'+cap(room)['publisher']);s,old,tag=co.request('GET',r+'/publication_lease');renew={**old,'expires_at':now()+1800};assert co.request('PUT',r+'/publication_lease',renew,etag=tag)[0]==200
time.sleep(.6);assert DB(cap(room)['publisher']).patch(build(owner.get(r+'/publication'),renew,room=room))==200
results.append({'case':'lease_renewal','same_fence':renew['fence']==l['fence'],'publish_after_original_expiry':True})
# Competing complete bundles: one old expected version loses, then retries successfully.
room,r,l,pa=fresh();control=owner.get(r+'/publication');pb=build(control,l,room=room,request='other',message_id=1002)
with concurrent.futures.ThreadPoolExecutor(2) as pool:statuses=list(pool.map(lambda p:DB(cap(room)['publisher']).patch(p),[pa,pb]))
assert sorted(statuses)==[200,401],statuses
loser='op-1' if statuses[0]!=200 else 'other';assert DB(cap(room)['publisher']).patch(build(owner.get(r+'/publication'),l,room=room,request=loser,message_id=1003))==200
assert owner.get(r+'/state/unread_event_cursor')==2 and owner.get(r+'/state/change_event_cursor')==2
results.append({'case':'competing_publications_and_retry','initial_statuses':statuses,'final_unread_sequence':2,'final_change_sequence':2})
# Same request mapping is create-only, even with a different complete payload and new ID.
room,r,l,pa=fresh()
with concurrent.futures.ThreadPoolExecutor(2) as pool:statuses=list(pool.map(lambda _:DB(cap(room)['publisher']).patch(pa),range(2)))
assert sorted(statuses)==[200,401]
before=snapshot(room);conflict=build(owner.get(r+'/publication'),l,room=room,body='different content',message_id=1002);assert DB(cap(room)['publisher']).patch(conflict)==401;assert snapshot(room)==before
results.append({'case':'concurrent_duplicates_and_conflicting_request','statuses':statuses,'conflict_status':401,'one_message_and_event':True})
# Existing normal direct listener remains authorized and bounded at its canonical path.
reader=DB({'uid':'alice','token':{'chat_session':'sess'}});delivered=reader.get(r+'/messages',{'orderBy':'"cursor"','limitToLast':30});assert delivered['1001']['id']=='1001'
assert reader.patch({r+'/messages/forged':{'body':'client'}})==401
results.append({'case':'canonical_latest30_listener_compatibility','read_status':200,'limit':30,'afterCursor':None,'client_write_status':401})
folder=Path(__file__).parent/'artifacts';folder.mkdir(exist_ok=True)
artifact={'namespace':'demo-zostream-default-rtdb','host':'127.0.0.1:9004','rules_sha256':hashlib.sha256(json.dumps(rules.build(),sort_keys=True,separators=(',',':')).encode()).hexdigest(),'cases':results,'case_count':len(results),'all_passed':True}
(folder/'security-results.json').write_text(json.dumps(artifact,indent=2)+'\n');print(json.dumps({'case_count':len(results),'all_passed':True},indent=2))
