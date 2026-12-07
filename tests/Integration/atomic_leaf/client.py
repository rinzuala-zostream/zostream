"""Local-demo-only REST harness. Owner is fixture setup/inspection, never publication fallback."""
import hashlib,json,time,urllib.request,urllib.parse,urllib.error
HOST='127.0.0.1:9004';NAMESPACE='demo-zostream-default-rtdb'
def now():return int(time.time()*1000)
def key(n):return str(n).zfill(20)
class DB:
 def __init__(self,identity=None,unauthenticated=False):self.identity=identity;self.unauthenticated=unauthenticated;self.operations=[]
 def request(self,method,path='',value=None,etag=None,query=None):
  assert HOST=='127.0.0.1:9004' and NAMESPACE=='demo-zostream-default-rtdb'
  params={'ns':NAMESPACE}
  if self.identity is not None:params['auth_variable_override']=json.dumps(self.identity if isinstance(self.identity,dict) else {'uid':self.identity},separators=(',',':'))
  params.update(query or {})
  raw=None if method=='GET' else json.dumps(value,separators=(',',':'),ensure_ascii=False).encode()
  headers={'Content-Type':'application/json'}
  if not self.unauthenticated:headers['Authorization']='Bearer owner'
  if method=='GET' and not query:headers['X-Firebase-ETag']='true'
  if etag is not None:headers['If-Match']=etag
  start=time.perf_counter();req=urllib.request.Request('http://'+HOST+'/'+path+'.json?'+urllib.parse.urlencode(params),data=raw,headers=headers,method=method)
  try:
   with urllib.request.build_opener(urllib.request.ProxyHandler({})).open(req,timeout=20) as response:status=response.status;body=response.read();tag=response.headers.get('ETag')
  except urllib.error.HTTPError as e:status=e.code;body=e.read();tag=e.headers.get('ETag')
  self.operations.append({'method':method,'path':path,'conditional':etag is not None,'payload_bytes':len(raw or b''),'response_bytes':len(body),'status':status,'ms':(time.perf_counter()-start)*1000})
  return status,json.loads(body) if body else None,tag
 def get(self,path,query=None):
  status,value,_=self.request('GET',path,query=query);assert status==200,(path,status,value);return value
 def set(self,path,value):
  status,data,_=self.request('PUT',path,value);assert status==200,(path,status,data)
 def patch(self,updates):return self.request('PATCH','',updates)[0]
def cap(room='alpha',worker='A',actor='alice',session='sess',scope='create'):
 identity='cp-'+hashlib.sha256(f'{room}:{actor}:{session}:{worker}'.encode()).hexdigest()[:40]
 return {'room':room,'actor':actor,'session':session,
         'operation':scope,'scope':scope,'publisher':identity,'expires_at':now()+3600000,'revoked':False,
         'proof':'fixture-proof'}
def seed(owner,room='alpha',members=2,history=1):
 stamp=now();prefix='chat_v1/rooms/'+room
 values={prefix+'/state':{'active':True,'can_send':True,'room_type':'global','sync_cursor':history,'publication_version':0,'unread_event_cursor':0,'change_event_cursor':0,'expires_at':stamp+3600000},prefix+'/last_message_id':str(history),prefix+'/publication':{'version':0,'cursor':history,'message_id':str(history),'unread_seq':0,'change_seq':0},prefix+'/publication_lease':{'owner':'none','fence':0,'expires_at':0},prefix+'/members/alice':{'active':True,'can_send':True},prefix+'/members/bob':{'active':False,'can_send':False},prefix+'/blocked/bob':{'blocked_by':'moderator'},'chat_v1/access/alice/sess':{'expires_at':stamp+3600000,'revoked':False},'chat_v1/last_cursor':max(stamp*1000,owner.get('chat_v1/last_cursor') or 0)}
 for i in range(max(0,members-2)):values[prefix+f'/members/synthetic-{i}']={'active':True,'can_send':True}
 for worker in ['A','B']:
  c=cap(room,worker);pub=c['publisher'];values['chat_v1/publication_capabilities/'+pub]=c;values['chat_v1/publication_capabilities/coord-'+pub]=cap(room,worker,scope='lease');values['chat_v1/publication_capabilities/id-'+pub]=cap(room,worker,scope='allocate')
 if history:
  # Bulk setup is excluded from ordinary-send counters; canonical history is never removed.
  values[prefix+'/messages']={str(i):{'id':str(i),'body':'synthetic historical '+('x'*96),'cursor':i,'sender_id':'alice','kind':'message','revision':i} for i in range(1,history+1)}
  values[prefix+'/unread_events/old']={'message_id':'1','cursor':0};values[prefix+'/change_events/old']={'message_id':'1','cursor':0};values['chat_v1/room_message_index/'+room+'/'+key(1)]={'sender_id':'alice','deleted':False}
 status,response,_=owner.request('PATCH','',values)
 assert status==200,(status,str(response)[:1000])
 return prefix
def lease(owner,room='alpha',worker='A',duration=5000):
 pub=cap(room,worker)['publisher'];db=DB('coord-'+pub);path=f'chat_v1/rooms/{room}/publication_lease'
 status,old,tag=db.request('GET',path);assert status==200
 value={'owner':pub,'fence':old['fence']+1,'expires_at':now()+duration}
 return db.request('PUT',path,value,etag=tag),value
def build(control,lease_value,room='alpha',request='op-1',message_id=1001,body='synthetic publication',actor='alice',session='sess'):
 r=f'chat_v1/rooms/{room}';version=control['version']+1;unread=control['unread_seq']+1;change=control['change_seq']+1;mid=str(message_id)
 digest=hashlib.sha256(json.dumps({'room':room,'actor':actor,'session':session,'request':request,'body':body},sort_keys=True,separators=(',',':')).encode()).hexdigest()
 h={'version':version,'expected_version':control['version'],'cursor':message_id,'message_id':mid,'request_id':request,'actor':actor,'session':session,'digest':digest,'fence':lease_value['fence'],'unread_seq':unread,'change_seq':change,'unread_key':key(unread),'change_key':key(message_id)}
 common={'message_id':mid,'request_id':request,'request_hash':digest,'sender_id':actor,'session_id':session,'room_id':room,'publication_version':version,'publication_fence':lease_value['fence']}
 msg={**common,'id':mid,'client_op_id':request,'body':body,'kind':'message','cursor':message_id,'revision':message_id,'deleted':False,'spoiler':False,'created_at_iso':'2026-12-05T00:00:00Z','sender_name':'Synthetic Alice'};del msg['message_id'];del msg['request_id']
 return {f'chat_v1/room_message_index/{room}/{key(message_id)}':{'sender_id':actor,'deleted':False},f'{r}/messages/{mid}':msg,f'chat_v1/room_requests/{room}/{actor}/{request}':mid,f'chat_v1/request_commits/{room}/{actor}/{request}':common,f'{r}/publication':h,f'{r}/state/publication_version':version,f'{r}/last_message_id':mid,f'{r}/state/sync_cursor':message_id,f'{r}/state/unread_event_cursor':unread,f'{r}/state/change_event_cursor':change,f'{r}/unread_events/{key(unread)}':{**common,'kind':'created','deleted':False,'cursor':unread},f'{r}/change_events/{key(message_id)}':{**common,'kind':'created','cursor':message_id,'sequence':change,'revision':message_id},f'chat_v1/publication_outbox/{room}/{mid}':{**common,'status':'pending','kind':'room_notification','cursor':message_id}}
