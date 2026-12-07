#!/usr/bin/env python3
"""Disposable Laravel + native SDK + MariaDB + Redis + RTDB fault/performance proof.
Requires verify.py's exact Rules security gate first; never mounts a production adapter.
"""
from http.client import IncompleteRead
import argparse,concurrent.futures,hashlib,json,math,os,signal,socket,subprocess,tempfile,time,uuid,urllib.request,urllib.error
from pathlib import Path
from client import DB,seed,cap,lease,key
import rules
ROOT=Path(__file__).resolve().parents[3];HERE=Path(__file__).parent;ART=HERE/'artifacts'
def stats(v):
 s=sorted(v);return {'samples':len(s),'median':s[len(s)//2],'p95':s[min(len(s)-1,math.ceil(.95*len(s))-1)],'max':s[-1]}
def wait(url,seconds=25):
 end=time.monotonic()+seconds;last='no response'
 while time.monotonic()<end:
  try:
   with urllib.request.urlopen(url,timeout=.5) as r:
    raw=r.read();last=raw[:500];return json.loads(raw)
  except urllib.error.HTTPError as e:last=(e.code,e.read()[:500]);time.sleep(.1)
  except (OSError,ValueError) as e:last=(str(e),last);time.sleep(.1)
 raise RuntimeError('Service failed to become ready: '+url+' '+str(last))
def http(room,request,body,token='token-a',fault=None):
 data={'room':room,'request_id':request,'body':body}
 if fault:data['_fault']=fault
 req=urllib.request.Request('http://127.0.0.1:18184/poc/publish',data=json.dumps(data).encode(),headers={'Content-Type':'application/json','Accept':'application/json','Authorization':'Bearer '+token,'Device-Token':'sess'},method='POST');start=time.perf_counter()
 try:
  with urllib.request.urlopen(req,timeout=35) as r:status=r.status;raw=r.read()
 except urllib.error.HTTPError as e:status=e.code;raw=e.read()
 try:value=json.loads(raw)
 except ValueError:raise RuntimeError((status,raw[:1000]))
 value['http_ms']=(time.perf_counter()-start)*1000
 return status,value
def accepted(result):
 status,value=result
 if status!=201:
  metrics=value.get('metrics',{});raise AssertionError((status,value.get('data',value),{k:v for k,v in metrics.items() if k!='operations'},metrics.get('operations',[])[-3:]))
 return value

def main():
 parser=argparse.ArgumentParser();parser.add_argument('--repetitions',type=int,default=20);parser.add_argument('--quick',action='store_true');args=parser.parse_args()
 security=json.loads((ART/'security-results.json').read_text());digest=hashlib.sha256(json.dumps(rules.build(),sort_keys=True,separators=(',',':')).encode()).hexdigest()
 assert security['all_passed'] and security['rules_sha256']==digest,'Exact primitive security gate has not passed'
 for port in [13316,16389,9005,18184]:
  with socket.socket() as s:s.bind(('127.0.0.1',port))
 owner=DB();assert owner.get('.settings/rules')==rules.build()
 work=Path(tempfile.mkdtemp(prefix='zo-atomic-http-',dir='/private/tmp'));dbdir=work/'mariadb';dbdir.mkdir();schema='poc_atomic_'+uuid.uuid4().hex[:12];procs=[];handles=[]
 def start(command,name,env=None):
  log=(work/(name+'.log')).open('w');handles.append(log);p=subprocess.Popen(command,cwd=ROOT,env=env,stdout=log,stderr=subprocess.STDOUT,start_new_session=True);procs.append(p);return p
 def stop(p):
  if p.poll() is None:
   os.killpg(p.pid,signal.SIGTERM)
   try:p.wait(timeout=8)
   except subprocess.TimeoutExpired:os.killpg(p.pid,signal.SIGKILL);p.wait()
 try:
  subprocess.run(['/opt/homebrew/opt/mariadb/bin/mariadb-install-db','--no-defaults','--datadir='+str(dbdir),'--auth-root-authentication-method=normal','--skip-test-db'],stdout=(work/'mariadb-init.log').open('w'),stderr=subprocess.STDOUT,check=True)
  sqlproc=start(['/opt/homebrew/bin/mariadbd','--no-defaults','--datadir='+str(dbdir),'--socket='+str(work/'mysql.sock'),'--pid-file='+str(work/'mysql.pid'),'--port=13316','--bind-address=127.0.0.1','--skip-log-bin','--innodb-buffer-pool-size=64M','--max-connections=20','--performance-schema=OFF'],'mariadb')
  sql=['/opt/homebrew/bin/mariadb','--no-defaults','--protocol=tcp','--host=127.0.0.1','--port=13316','--user=root','--batch','--skip-column-names']
  end=time.monotonic()+30
  while time.monotonic()<end:
   probe=subprocess.run(sql+['-e','SELECT @@datadir'],capture_output=True,text=True)
   if probe.returncode==0:assert Path(probe.stdout.strip()).resolve()==dbdir.resolve();break
   assert sqlproc.poll() is None,'MariaDB exited';time.sleep(.2)
  else:raise RuntimeError('MariaDB not ready')
  init=f"CREATE DATABASE {schema}; USE {schema}; CREATE TABLE poc_sessions(token VARCHAR(80) PRIMARY KEY, actor VARCHAR(50), session VARCHAR(50), worker VARCHAR(10)); INSERT INTO poc_sessions VALUES('token-a','alice','sess','A'),('token-b','alice','sess','B'); CREATE TABLE poc_audit(id BIGINT AUTO_INCREMENT PRIMARY KEY, request_id VARCHAR(100),actor VARCHAR(50),message_id VARCHAR(32) NULL,version BIGINT NULL,outcome INTEGER);"
  subprocess.run(sql+['-e',init],check=True)
  redis=start(['/opt/homebrew/bin/redis-server','--bind','127.0.0.1','--port','16389','--save','','--appendonly','no','--dir',str(work)],'redis')
  proxy=start(['python3',str(ROOT/'tests/Integration/rtdb_delay_proxy.py'),'--listen','127.0.0.1:9005','--upstream','127.0.0.1:9004','--drop-marker','__drop_response__','--metrics-file',str(work/'proxy.jsonl')],'proxy')
  env=os.environ.copy();env.update(APP_ENV='atomic_leaf_poc',APP_DEBUG='false',APP_KEY='base64:cG9jLXN5bnRoZXRpYy1vbmx5LWtleS0wMTIzNDU2Nzg=',DB_CONNECTION='mysql',DB_HOST='127.0.0.1',DB_PORT='13316',DB_DATABASE=schema,DB_USERNAME='root',DB_PASSWORD='',DB_SOCKET='',REDIS_HOST='127.0.0.1',REDIS_PORT='16389',FIREBASE_DATABASE_EMULATOR_HOST='127.0.0.1:9005',FIREBASE_DATABASE_URL='https://demo-zostream-default-rtdb.firebaseio.com',GOOGLE_CLOUD_PROJECT='demo-zostream',FIREBASE_CREDENTIALS='',GOOGLE_APPLICATION_CREDENTIALS='',PHP_CLI_SERVER_WORKERS='4',HTTP_PROXY='',HTTPS_PROXY='',ALL_PROXY='',NO_PROXY='127.0.0.1,localhost')
  for name in ['CHAT_REALTIME_UNREAD_ENABLED','CHAT_SHARED_ROOM_EVENTS_ENABLED','CHAT_SHARED_ROOM_EVENTS_ONLY','CHAT_SHARED_ROOM_EVENTS_COMPATIBILITY_VERIFIED','CHAT_SHARED_ROOM_EVENTS_PUBLICATION_SAFE']:env[name]='false'
  def server():return start(['php','-d','display_errors=0','-d','error_reporting=E_ALL & ~E_DEPRECATED','-S','127.0.0.1:18184',str(HERE/'http_adapter.php')],'laravel-'+uuid.uuid4().hex[:5],env)
  api=server();health=wait('http://127.0.0.1:18184/poc/health');assert health['firebase_sdk']=='8.6.0' and health['gates']==[False]*5,health
  results={'environment':health,'rules_sha256':digest,'work_directory':str(work),'http_proofs':[],'performance':[]}
  def proof(name,detail):results['http_proofs'].append({'case':name,**detail});print(name,flush=True)
  room='http-'+uuid.uuid4().hex[:12];r=seed(owner,room)
  first=accepted(http(room,'first','synthetic first'));assert first['metrics']['full_history_reads']==0 and first['metrics']['full_member_reads']==0
  proof('real_laravel_sdk_send',{'id':first['data']['id'],'pid':first['worker_pid'],'metrics':first['metrics']})
  before=owner.get(r+'/publication');failure=http(room,'before-fail','synthetic before-fail',fault='before_commit');assert failure[0]==503,failure;assert owner.get(r+'/publication')==before and owner.get(f'chat_v1/request_commits/{room}/alice/before-fail') is None
  retried=accepted(http(room,'before-fail','synthetic before-fail'));proof('failure_before_commit_retry',{'failed_status':503,'id':retried['data']['id'],'failed_metrics':failure[1]['metrics']})
  before=owner.get(r+'/publication')
  with concurrent.futures.ThreadPoolExecutor(2) as pool:duplicates=list(pool.map(lambda token:accepted(http(room,'duplicate','synthetic duplicate',token)),['token-a','token-b']))
  assert duplicates[0]['data']['id']==duplicates[1]['data']['id'];assert owner.get(r+'/publication')['version']==before['version']+1
  proof('concurrent_identical_request_ids',{'ids':[x['data']['id'] for x in duplicates],'pids':[x['worker_pid'] for x in duplicates],'metrics':[x['metrics'] for x in duplicates]})
  before=owner.get(r+'/publication');conflict=http(room,'duplicate','different payload');assert conflict[0]==409 and owner.get(r+'/publication')==before
  proof('request_id_conflict',{'status':409,'metrics':conflict[1]['metrics']})
  before=owner.get(r+'/publication')
  try:
   http(room,'api-response-loss','synthetic API response loss',fault='after_commit_response_loss')
   raise AssertionError('Expected a truncated successful API response')
  except IncompleteRead:pass
  committed=owner.get(f'chat_v1/request_commits/{room}/alice/api-response-loss');assert committed
  recovered=accepted(http(room,'api-response-loss','synthetic API response loss'));assert recovered['data']['id']==committed['message_id'] and recovered['data']['idempotent']
  assert owner.get(r+'/publication')['version']==before['version']+1
  proof('lost_api_http_response_retry',{'same_committed_id':True,'metrics':recovered['metrics']})
  ambiguous=accepted(http(room,'ambiguous','__drop_response__ synthetic ambiguous'));assert ambiguous['data']['idempotent'],ambiguous
  proof('successful_commit_lost_http_response',{'id':ambiguous['data']['id'],'metrics':ambiguous['metrics']})
  before=owner.get(r+'/publication')
  with concurrent.futures.ThreadPoolExecutor(1) as pool:
   future=pool.submit(http,room,'stale-a','__hold_publication__ synthetic stale A')
   with urllib.request.urlopen('http://127.0.0.1:9005/__poc/wait',timeout=25) as response:assert response.status==200
   time.sleep(1.35)
   b=accepted(http(room,'distinct-b','synthetic newer B','token-b'));assert b['advisory_lock_acquired']
   with urllib.request.urlopen(urllib.request.Request('http://127.0.0.1:9005/__poc/release',data=b'',method='POST'),timeout=5):pass
   a=accepted(future.result(timeout=35))
  after=owner.get(r+'/publication');assert after['version']==before['version']+2 and after['unread_seq']==before['unread_seq']+2 and after['change_seq']==before['change_seq']+2
  assert int(a['data']['id'])>int(b['data']['id']) and owner.get(r+'/last_message_id')==a['data']['id']
  for result in [a,b]:
   mid=result['data']['id'];assert owner.get(r+'/messages/'+mid) and owner.get(f'chat_v1/publication_outbox/{room}/{mid}')
  proof('stale_worker_race',{'a_id':a['data']['id'],'b_id':b['data']['id'],'a_pid':a['worker_pid'],'b_pid':b['worker_pid'],'both_redis_leases_acquired':a['advisory_lock_acquired'] and b['advisory_lock_acquired'],'a_metrics':a['metrics'],'b_metrics':b['metrics'],'version_delta':2,'unread_delta':2,'change_delta':2})
  oldpids={x['worker_pid'] for x in [first,retried,ambiguous,a,b,*duplicates]};stop(api);api=server();wait('http://127.0.0.1:18184/poc/health');time.sleep(1.05)
  before=owner.get(r+'/publication');restarted=accepted(http(room,'ambiguous','__drop_response__ synthetic ambiguous'));assert restarted['data']['id']==ambiguous['data']['id'] and restarted['data']['idempotent'] and restarted['worker_pid'] not in oldpids;assert owner.get(r+'/publication')==before
  proof('process_restart_and_expired_lease_retry',{'same_id':True,'new_pid':restarted['worker_pid'],'metrics':restarted['metrics']})
  # History-size/member scaling: actual publication traces, no membership/history collection GET.
  histories=[1,1000] if args.quick else [1,10000,100000]
  members=[2,20] if args.quick else [2,20,100,1000,6000]
  repeats=3 if args.quick else args.repetitions
  targets={}
  for history in histories:
   target=f'perf-shared-{history}-'+uuid.uuid4().hex[:7]
   targets[history]=(target,seed(owner,target,2,history))
  previous_size=2
  for size in members:
   for history in histories:
    target,prefix=targets[history]
    # Grow only membership metadata; reuse immutable history instead of duplicating
    # 100k transcripts for every size. No historical record is removed/replaced.
    additions={prefix+f'/members/synthetic-{n}':{'active':True,'can_send':True} for n in range(max(0,previous_size-2),max(0,size-2))}
    if additions:assert owner.patch(additions)==200
    before_control=owner.get(prefix+'/publication');runs=[]
    for n in range(repeats):runs.append(accepted(http(target,f'members-{size}-request-{n}','synthetic performance '+('chat text '*20))))
    assert all(x['metrics']['full_member_reads']==0 and x['metrics']['full_history_reads']==0 for x in runs)
    assert owner.get(prefix+'/publication')['version']==before_control['version']+repeats and owner.get(prefix+'/state/unread_event_cursor')==before_control['unread_seq']+repeats
    for mid in ['1',str(history)]:assert owner.get(prefix+'/messages/'+mid)['body'].startswith('synthetic historical')
    entry={'members':size,'historical_messages':history,'existing_messages_before':history+before_control['version'],'publication_latency_ms':stats([x['publication_ms'] for x in runs]),'http_latency_ms':stats([x['http_ms'] for x in runs]),'firebase_gets':stats([x['metrics']['firebase_gets'] for x in runs]),'conditional_writes':stats([x['metrics']['conditional_writes'] for x in runs]),'transaction_calls':stats([x['metrics']['transaction_calls'] for x in runs]),'payload_bytes':stats([x['metrics']['serialized_request_payload_bytes'] for x in runs]),'patch_attempts':stats([x['metrics']['rules_guarded_patch_attempts'] for x in runs]),'full_member_reads':0,'full_history_reads':0,'runs':runs}
    results['performance'].append(entry);(ART/'http-progress-results.json').write_text(json.dumps(results,indent=2)+'\n');print('performance',size,history,flush=True)
   previous_size=size
  # Same-room contention uses multiple real workers/capabilities, then bounded retries.
  room='contended-'+uuid.uuid4().hex[:8];r=seed(owner,room,20,10000)
  with concurrent.futures.ThreadPoolExecutor(8) as pool:runs=list(pool.map(lambda n:accepted(http(room,f'burst-{n}','synthetic burst '+str(n),'token-a' if n%2==0 else 'token-b')),range(8)))
  ids=[x['data']['id'] for x in runs];assert len(set(ids))==8 and owner.get(r+'/publication')['version']==8 and owner.get(r+'/state/unread_event_cursor')==8 and owner.get(r+'/state/change_event_cursor')==8
  results['contention']={'requests':8,'unique_messages':8,'latency_ms':stats([x['publication_ms'] for x in runs]),'attempts':[x['metrics']['attempts'] for x in runs],'runs':runs}
  wire=[json.loads(x) for x in (work/'proxy.jsonl').read_text().splitlines()];held=[x for x in wire if x.get('was_held')];dropped=[x for x in wire if x.get('dropped_response')]
  assert len(held)==1 and held[0]['upstream_status']==401,held
  assert len(dropped)==1 and dropped[0]['upstream_status']==200,dropped
  stale_intent=next(iter(held[0]['publication_intents'].values()));stale_room=next(iter(held[0]['publication_intents'])).removesuffix('/publication');assert owner.get(stale_room+'/messages/'+stale_intent['message_id']) is None
  results['fault_proxy']={'held_stale_patch_status':401,'dropped_response_after_commit_status':200,'wire_log':str(work/'proxy.jsonl'),'captured_stale_intent':stale_intent}
  tables=subprocess.check_output(sql+[schema,'-e','SHOW TABLES'],text=True).splitlines();assert sorted(tables)==['poc_audit','poc_sessions'];results['sql_tables']=tables
  results['all_passed']=True;(ART/('http-quick-results.json' if args.quick else 'http-results.json')).write_text(json.dumps(results,indent=2)+'\n')
  print(json.dumps({'all_passed':True,'performance_rows':len(results['performance']),'health':health},indent=2))
 finally:
  for p in reversed(procs):stop(p)
  for h in handles:h.close()
if __name__=='__main__':main()
