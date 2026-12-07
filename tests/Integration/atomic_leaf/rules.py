#!/usr/bin/env python3
"""Exact demo-only leaf Rules fixture. Never writes production rules/config."""
import json
from pathlib import Path
ROOT=Path(__file__).resolve().parents[3]
# Use the production-shaped capability registry written by
# ChatPublicationCapabilityIssuer.  The former poc_control path was only a
# POC fixture and made every otherwise-valid restricted publication fail the
# guard because the issuer never writes that synthetic tree.
CAP="root.child('chat_v1/publication_capabilities').child(auth.uid)"
def v(s,path):return f"{s}.child('{path}').val()"
def room(s='root'):return f"{s}.child('chat_v1/rooms').child($room)"
def guard(scope):
 r=room();actor=v(CAP,'actor');session=v(CAP,'session')
 return ' && '.join(["auth != null",f"{v(CAP,'scope')} === '{scope}'",f"{v(CAP,'room')} === $room",f"{v(CAP,'expires_at')} > now",f"root.child('chat_v1/access').child({actor}).child({session}).child('expires_at').val() > now",f"root.child('chat_v1/access').child({actor}).child({session}).child('revoked').val() !== true",f"root.child('chat_v1/session_revocations').child({actor}).child({session}).exists() !== true",f"{r}.child('members').child({actor}).child('active').val() === true",f"{r}.child('members').child({actor}).child('can_send').val() === true",f"{r}.child('members').child({actor}).child('banned').val() !== true",f"!{r}.child('blocked').child({actor}).exists()",f"!{r}.child('banned').child({actor}).exists()",f"{v(r,'state/active')} === true",f"{v(r,'state/can_send')} === true",f"(!{r}.child('state/expires_at').exists() || {v(r,'state/expires_at')} > now || {v(r,'state/watch_active')} === true)"])
def padded(key,number):
 # Exact 20-digit zero padding, using only documented RTDB string operations.
 n=f"('' + {number})"
 return f"{key}.isString() && {key}.val().length === 20 && {key}.val().matches(/^[0-9]{{20}}$/) && {key}.val().endsWith({n}) && {key}.val().replace('0','') === {n}.replace('0','')"
def bundle(depth):
 nr='newData'+'.parent()'*depth; r=room(nr);old=room();h=f"{r}.child('publication')";prev=f"{old}.child('publication')"
 actor=v(CAP,'actor');session=v(CAP,'session');mid=v(h,'message_id');rid=v(h,'request_id');cursor=v(h,'cursor');seq=v(h,'version')
 msg=f"{r}.child('messages').child({mid})";mapping=f"{nr}.child('chat_v1/room_requests').child($room).child({actor}).child({rid})";commit=f"{nr}.child('chat_v1/request_commits').child($room).child({actor}).child({rid})"
 unread=f"{r}.child('unread_events').child({v(h,'unread_key')})";change=f"{r}.child('change_events').child({v(h,'change_key')})";outbox=f"{nr}.child('chat_v1/publication_outbox').child($room).child({mid})"
 checks=[guard('create'),f"{v(old,'publication_lease/owner')} === auth.uid",f"{v(old,'publication_lease/expires_at')} > now",f"{v(h,'fence')} === {v(old,'publication_lease/fence')}",f"{seq} === {v(prev,'version')} + 1",f"{v(h,'expected_version')} === {v(prev,'version')}",f"{v(h,'actor')} === {actor}",f"{v(h,'session')} === {session}",f"{h}.child('request_id').isString() && {rid}.length > 0 && {rid}.length <= 100",f"{h}.child('digest').isString() && {v(h,'digest')}.matches(/^[a-f0-9]{{64}}$/)",f"{h}.child('cursor').isNumber() && {cursor} % 1 === 0 && {cursor} > {v(prev,'cursor')} && {cursor} <= root.child('chat_v1/last_cursor').val() && {cursor} <= 9007199254740991",f"{mid} === '' + {cursor}",f"{v(h,'unread_seq')} === {v(old,'state/unread_event_cursor')} + 1",f"{v(h,'change_seq')} === {v(old,'state/change_event_cursor')} + 1",padded(f"{h}.child('unread_key')",v(h,'unread_seq')),padded(f"{h}.child('change_key')",cursor),f"!{old}.child('messages').child({mid}).exists()",f"!root.child('chat_v1/room_requests').child($room).child({actor}).child({rid}).exists()",f"!root.child('chat_v1/request_commits').child($room).child({actor}).child({rid}).exists()",f"!{old}.child('unread_events').child({v(h,'unread_key')}).exists()",f"!{old}.child('change_events').child({v(h,'change_key')}).exists()",f"!root.child('chat_v1/publication_outbox').child($room).child({mid}).exists()",f"{mapping}.val() === {mid}",f"{v(r,'last_message_id')} === {mid}",f"{v(r,'state/sync_cursor')} === {cursor}",f"{v(r,'state/publication_version')} === {seq}",f"{v(r,'state/unread_event_cursor')} === {v(h,'unread_seq')}",f"{v(r,'state/change_event_cursor')} === {v(h,'change_seq')}"]
 expected={'message_id':mid,'request_id':rid,'request_hash':v(h,'digest'),'sender_id':actor,'session_id':session,'room_id':'$room','publication_version':seq,'publication_fence':v(h,'fence')}
 for node in [msg,commit,unread,change,outbox]:
  for field,want in expected.items():
   if node==msg and field=='message_id':field='id'
   if node==msg and field=='request_id':field='client_op_id'
   checks.append(f"{v(node,field)} === {want}")
 checks += [f"!root.child('chat_v1/room_message_index').child($room).child({v(h,'change_key')}).exists()",f"{nr}.child('chat_v1/room_message_index').child($room).child({v(h,'change_key')}).child('sender_id').val() === {actor}",f"{nr}.child('chat_v1/room_message_index').child($room).child({v(h,'change_key')}).child('deleted').val() === false",f"{v(msg,'kind')} === 'message'",f"{v(msg,'cursor')} === {cursor}",f"{v(msg,'revision')} === {cursor}",f"{v(msg,'deleted')} === false",f"{msg}.child('body').isString() && {v(msg,'body')}.length > 0 && {v(msg,'body')}.length <= 4000",f"{v(unread,'kind')} === 'created'",f"{v(unread,'deleted')} === false",f"{v(unread,'cursor')} === {v(h,'unread_seq')}",f"{v(change,'kind')} === 'created'",f"{v(change,'cursor')} === {cursor}",f"{v(change,'sequence')} === {v(h,'change_seq')}",f"{v(change,'revision')} === {cursor}",f"{v(outbox,'status')} === 'pending'",f"{v(outbox,'kind')} === 'room_notification'",f"{v(outbox,'cursor')} === {cursor}"]
 return '('+' && '.join(checks)+')'
def leaf_guard(depth):
 nr='newData'+'.parent()'*depth; old=room(); h=room(nr)+".child('publication')"
 return ' && '.join([guard('create'),f"{v(h,'version')} === {v(old,'publication/version')}+1",f"{v(h,'fence')} === {v(old,'publication_lease/fence')}",f"{v(old,'publication_lease/owner')} === auth.uid",f"{v(old,'publication_lease/expires_at')} > now"])
def record(depth,fields,extra='true',create=True):
 rule=("!data.exists() && " if create else '')+"newData.exists() && newData.getPriority() === null && "+extra+' && '+leaf_guard(depth)
 return {'.write':rule,'.validate':"newData.hasChildren("+json.dumps(fields)+")",**{f:{'.validate':True} for f in fields},'$other':{'.validate':False}}
def build():
 rules=json.loads((ROOT/'Library/firebase/database.rules.json').read_text()); rr=rules['rules']
 # Existing unrelated public grants must not grant fixture server identities extra scope.
 def constrain(node):
  for k,val in node.items():
   if k=='.write' and val not in [False,'false']:
    node[k]="!(auth != null && root.child('poc_control/capabilities').child(auth.uid).exists()) && ("+str(val)+")"
   elif isinstance(val,dict):constrain(val)
 constrain(rr)
 cv=rr['chat_v1'];rooms=cv['rooms']['$room'];rooms['.write']=False
 rooms['.validate']="(auth != null && "+v(CAP,'scope')+" === 'lease') || "+bundle(3)
 pubread='('+guard('create')+') || ('+guard('lease')+')'
 fields=['message_id','request_id','request_hash','sender_id','session_id','room_id','publication_version','publication_fence']
 rooms['messages']['$messageId']=record(5,['id','client_op_id','body','kind','cursor','revision','deleted','spoiler','created_at_iso','sender_name','sender_is_admin','reply_to_id','reply','suggestion','invitation','moment',*filter(lambda f:f not in ['message_id','request_id'],fields)],"$messageId === newData.child('id').val() && $messageId === newData.parent().parent().child('publication/message_id').val()")
 rooms['messages']['$messageId']['spoiler']={'.validate':'newData.isBoolean()'}
 rooms['messages']['$messageId']['sender_name']={'.validate':'newData.isString() && newData.val().length <= 128'}
 rooms['messages']['$messageId']['created_at_iso']={'.validate':'newData.isString() && newData.val().length > 0'}
 rooms['messages']['$messageId']['.read']='('+guard('create')+") && data.child('sender_id').val() === "+v(CAP,'actor')
 rooms['publication']=record(4,['version','expected_version','cursor','message_id','request_id','actor','session','digest','fence','unread_seq','change_seq','unread_key','change_key'],create=False)
 rooms['publication']['.read']=pubread
 rooms['last_message_id']={'.write':'newData.exists() && newData.getPriority() === null && '+leaf_guard(4)}
 rooms.setdefault('state',{})['.write']=False
 for key in ['publication_version','sync_cursor','unread_event_cursor','change_event_cursor']:
  rooms['state'][key]={'.write':'newData.exists() && newData.getPriority() === null && '+leaf_guard(5)}
 rooms['unread_events']['$eventId']=record(5,fields+['kind','deleted','cursor'],"$eventId === newData.parent().parent().child('publication/unread_key').val()")
 rooms['change_events']['$eventId']=record(5,fields+['kind','cursor','sequence','revision'],"$eventId === newData.parent().parent().child('publication/change_key').val()")
 leaseGuard=guard('lease');lease=rooms['publication_lease']={'.read':leaseGuard,'.write':"newData.exists() && newData.getPriority() === null && "+leaseGuard+" && newData.child('owner').val() === "+v(CAP,'publisher')+" && newData.child('fence').isNumber() && newData.child('fence').val() % 1 === 0 && ((data.child('expires_at').val() <= now && newData.child('fence').val() === data.child('fence').val()+1 && newData.child('expires_at').val() > now && newData.child('expires_at').val() <= now+5000) || (data.child('owner').val() === newData.child('owner').val() && newData.child('fence').val() === data.child('fence').val() && (newData.child('expires_at').val() === 0 || (data.child('expires_at').val() > now && newData.child('expires_at').val() > data.child('expires_at').val() && newData.child('expires_at').val() <= now+5000))))",'.validate':"newData.hasChildren(['owner','fence','expires_at'])",'owner':{'.validate':'newData.isString()'},'fence':{'.validate':'newData.isNumber()'},'expires_at':{'.validate':'newData.isNumber()'},'$other':{'.validate':False}}
 mapping={'.read':'('+guard('create')+") && $actor === "+v(CAP,'actor'),'.write':"!data.exists() && newData.isString() && newData.getPriority() === null && $actor === "+v(CAP,'actor')+" && $request === newData.parent().parent().parent().parent().child('rooms').child($room).child('publication/request_id').val() && "+bundle(5)}
 cv['room_requests']={'$room':{'$actor':{'$request':mapping}}}
 commit=record(5,fields,"$actor === "+v(CAP,'actor')+" && $request === newData.child('request_id').val() && $request === newData.parent().parent().parent().parent().child('rooms').child($room).child('publication/request_id').val()")
 commit['.read']='('+guard('create')+") && $actor === "+v(CAP,'actor')
 cv['request_commits']={'$room':{'$actor':{'$request':commit}}}
 cv['publication_outbox']={'$room':{'$messageId':record(4,fields+['status','kind','cursor'],"$messageId === newData.child('message_id').val() && $messageId === newData.parent().parent().parent().child('rooms').child($room).child('publication/message_id').val()")}}
 index={'.write':"!data.exists() && newData.exists() && newData.getPriority() === null && $cursorKey === newData.parent().parent().parent().child('rooms').child($room).child('publication/change_key').val() && "+leaf_guard(4),'.validate':"newData.hasChildren(['sender_id','deleted'])",'sender_id':{'.validate':"newData.val() === "+v(CAP,'actor')},'deleted':{'.validate':'newData.val() === false'},'$other':{'.validate':False}}
 cv['room_message_index']={'$room':{'$cursorKey':index}}
 # Separate compact global ID allocator; no history transaction. Publication may leave ID gaps.
 allocator=guard('allocate').replace('$room',v(CAP,'room'))
 cv['last_cursor']={'.read':allocator,'.write':allocator+" && newData.isNumber() && newData.getPriority() === null && newData.val() % 1 === 0 && newData.val() > data.val() && newData.val() <= now*1000+1000000 && newData.val() <= 9007199254740991"}
 rr['poc_control']={'.read':False,'.write':False}
 # Retain the measured sibling-snapshot probe in the exact executable Rules artifact.
 rr['atomic_sibling_probe']={'.read':False,'.write':False,'rooms':{'$room':{'.write':False,'messages':{'$id':{'.write':"auth != null && auth.uid === 'probe' && !data.exists() && newData.exists() && newData.parent().parent().child('mapping').child($id).val() === $id"}},'mapping':{'$id':{'.write':"auth != null && auth.uid === 'probe' && !data.exists() && newData.exists() && newData.parent().parent().child('messages').child($id).child('id').val() === $id"}}}}}
 return rules
if __name__=='__main__':
 folder=Path(__file__).parent/'artifacts';folder.mkdir(exist_ok=True)
 path=folder/'database.rules.json';path.write_text(json.dumps(build(),indent=2)+'\n')
 config={'database':{'rules':str(path.resolve())},'emulators':{'singleProjectMode':False,'database':{'host':'127.0.0.1','port':9004},'ui':{'enabled':False},'hub':{'host':'127.0.0.1','port':4404},'logging':{'host':'127.0.0.1','port':4504}}}
 (folder/'firebase.json').write_text(json.dumps(config,indent=2)+'\n')
 print(path,len(path.read_bytes()))
