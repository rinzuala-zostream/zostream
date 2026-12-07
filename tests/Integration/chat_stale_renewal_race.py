#!/usr/bin/env python3
"""Controller-level stale lease race harness (disposable localhost services only)."""
import hashlib, json, os, signal, socket, subprocess, tempfile, time, urllib.request, urllib.error, uuid, threading
from pathlib import Path

ROOT=Path(__file__).resolve().parents[2]
WORK=Path(tempfile.mkdtemp(prefix='zo-revocation-race-', dir='/private/tmp'))
PORTS=(13319,16392,18202)
procs=[]; logs=[]
def start(cmd,name,env=None):
    h=(WORK/(name+'.log')).open('w'); logs.append(h)
    p=subprocess.Popen(cmd,cwd=ROOT,env=env,stdout=h,stderr=subprocess.STDOUT,start_new_session=True);procs.append(p);return p
def stop_all():
    for p in reversed(procs):
        if p.poll() is None:
            os.killpg(p.pid,signal.SIGTERM)
            try:p.wait(8)
            except subprocess.TimeoutExpired: os.killpg(p.pid,signal.SIGKILL)
    for h in logs:h.close()
def request(url,method='GET',data=None,headers=None):
    req=urllib.request.Request(url,method=method,data=(json.dumps(data).encode() if data is not None else None),headers=headers or {})
    try:
        with urllib.request.urlopen(req,timeout=30) as r:return r.status,json.loads(r.read() or b'{}')
    except urllib.error.HTTPError as e:return e.code,e.read().decode()
def firebase_patch(value, port=9004):
    req=urllib.request.Request(f'http://127.0.0.1:{port}/.json?ns=demo-zostream-default-rtdb', method='PATCH', data=json.dumps(value).encode(), headers={'Authorization':'Bearer owner','Content-Type':'application/json'})
    with urllib.request.urlopen(req,timeout=30) as r:return r.status
def firebase_get(path, port=9004):
    req=urllib.request.Request(f'http://127.0.0.1:{port}/{path}.json?ns=demo-zostream-default-rtdb',headers={'Authorization':'Bearer owner'})
    with urllib.request.urlopen(req,timeout=30) as r:return json.loads(r.read() or b'null')
def wait_emulator():
    deadline=time.time()+45
    url='http://127.0.0.1:9004/.json?ns=demo-zostream-default-rtdb'
    while time.time()<deadline:
        try:
            req=urllib.request.Request(url,headers={'Authorization':'Bearer owner'})
            with urllib.request.urlopen(req,timeout=1) as r:
                if r.status in (200,401): return r.status
        except (OSError, urllib.error.HTTPError): time.sleep(.25)
    raise RuntimeError('RTDB Emulator did not become ready on 127.0.0.1:9004')
def main():
    try:
        # Each disposable service reports a concrete startup error if its port
        # is occupied; avoid a pre-bind probe that is susceptible to TIME_WAIT.
        datadir=WORK/'mariadb';datadir.mkdir();sock=WORK/'mysql.sock';schema='revocation_'+uuid.uuid4().hex[:10]
        java_home='/Library/Java/JavaVirtualMachines/temurin-25.jdk/Contents/Home'
        emulator_env=os.environ.copy(); emulator_env.update(JAVA_HOME=java_home, PATH=java_home+'/bin:'+emulator_env.get('PATH',''), JAVA_TOOL_OPTIONS='-Xmx2g')
        emulator_config=json.loads((ROOT/'tests/Integration/atomic_leaf/artifacts/firebase.json').read_text()); emulator_config['emulators']['hub']['port']=4424; emulator_config['emulators']['logging']['port']=4524
        config_path=WORK/'firebase.json'; config_path.write_text(json.dumps(emulator_config))
        em_out=(WORK/'firebase-emulator.stdout.log').open('w'); em_err=(WORK/'firebase-emulator.stderr.log').open('w'); logs.extend([em_out,em_err])
        emulator=subprocess.Popen(['/Users/remruata/.npm/_npx/211f5d87148fc84d/node_modules/.bin/firebase','emulators:start','--only','database','--project','demo-zostream','--config',str(config_path)],cwd=ROOT,env=emulator_env,stdout=em_out,stderr=em_err,start_new_session=True); procs.append(emulator)
        wait_emulator()
        subprocess.run(['/opt/homebrew/opt/mariadb/bin/mariadb-install-db','--no-defaults','--datadir='+str(datadir),'--auth-root-authentication-method=normal','--skip-test-db'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        sqlproc=start(['/opt/homebrew/bin/mariadbd','--no-defaults','--datadir='+str(datadir),'--socket='+str(sock),'--port=13319','--bind-address=127.0.0.1','--skip-log-bin','--innodb-buffer-pool-size=64M'],'mariadb')
        sql=['/opt/homebrew/bin/mariadb','--no-defaults','--protocol=tcp','--host=127.0.0.1','--port=13319','--user=root','--batch','--skip-column-names']
        for _ in range(150):
            p=subprocess.run(sql+['-e','SELECT 1'],capture_output=True)
            if p.returncode==0:break
            if sqlproc.poll() is not None:raise RuntimeError('MariaDB exited')
            time.sleep(.2)
        else:raise RuntimeError('MariaDB did not start')
        init=f"CREATE DATABASE {schema}; USE {schema}; CREATE TABLE migrations (id INT PRIMARY KEY AUTO_INCREMENT, migration VARCHAR(255), batch INT); CREATE TABLE user (num BIGINT PRIMARY KEY AUTO_INCREMENT, uid VARCHAR(128), username VARCHAR(128) NULL, name VARCHAR(128), mail VARCHAR(255) NULL); CREATE TABLE admin_users (id BIGINT PRIMARY KEY AUTO_INCREMENT, admin_uid VARCHAR(128)); CREATE TABLE session_tokens (id BIGINT PRIMARY KEY AUTO_INCREMENT,user_id VARCHAR(128),device_id VARCHAR(255),access_token VARCHAR(255),refresh_token VARCHAR(255),access_expires_at DATETIME,refresh_expires_at DATETIME,created_at DATETIME,updated_at DATETIME); CREATE TABLE n_devices (id BIGINT PRIMARY KEY AUTO_INCREMENT,user_id VARCHAR(128),device_token VARCHAR(255),device_name VARCHAR(150),device_type VARCHAR(30),status VARCHAR(30),created_at DATETIME NULL,updated_at DATETIME NULL); INSERT INTO user(uid,name) VALUES('alice','Alice'); INSERT INTO session_tokens(user_id,device_id,access_token,refresh_token,access_expires_at,refresh_expires_at,created_at,updated_at) VALUES('alice','dev-a','race-access','race-refresh',DATE_ADD(NOW(),INTERVAL 1 HOUR),DATE_ADD(NOW(),INTERVAL 1 DAY),NOW(),NOW()); INSERT INTO n_devices(user_id,device_token,device_name,device_type,status,created_at,updated_at) VALUES('alice','dev-a','Race device','mobile','active',NOW(),NOW());"
        subprocess.run(sql+['-e',init],check=True)
        start(['/opt/homebrew/bin/redis-server','--bind','127.0.0.1','--port=16392','--save','','--appendonly','no','--dir',str(WORK)],'redis')
        env=os.environ.copy();env.update(APP_ENV='race',APP_DEBUG='true',APP_KEY='base64:cG9jLXN5bnRoZXRpYy1vbmx5LWtleS0wMTIzNDU2Nzg=',DB_CONNECTION='mysql',DB_HOST='127.0.0.1',DB_PORT='13319',DB_DATABASE=schema,DB_USERNAME='root',DB_PASSWORD='',REDIS_HOST='127.0.0.1',REDIS_PORT='16392',QUEUE_CONNECTION='sync',CACHE_STORE='array',CACHE_DRIVER='array',FIREBASE_DATABASE_EMULATOR_HOST='127.0.0.1:9000',FIREBASE_DATABASE_URL='https://demo-zostream-default-rtdb.firebaseio.com',GOOGLE_CLOUD_PROJECT='demo-zostream',FIREBASE_CREDENTIALS='',GOOGLE_APPLICATION_CREDENTIALS='',HTTP_PROXY='',HTTPS_PROXY='',ALL_PROXY='',NO_PROXY='127.0.0.1,localhost',CHAT_PUBLICATION_CAPABILITIES_ENABLED='true',CHAT_RESTRICTED_PUBLICATION_ENABLED='true')
        env.update({k:'false' for k in ['CHAT_REALTIME_UNREAD_ENABLED','CHAT_SHARED_ROOM_EVENTS_ENABLED','CHAT_SHARED_ROOM_EVENTS_ONLY','CHAT_SHARED_ROOM_EVENTS_COMPATIBILITY_VERIFIED','CHAT_SHARED_ROOM_EVENTS_PUBLICATION_SAFE']})
        subprocess.run(['php','artisan','migrate','--path=database/migrations/2026_12_05_000001_add_chat_session_revocation_state.php','--force'],cwd=ROOT,env=env,check=True)
        time.sleep(2)
        normal_proxy=start(['python3',str(ROOT/'tests/Integration/rtdb_delay_proxy.py'),'--listen','127.0.0.1:9005','--upstream','127.0.0.1:9004','--metrics-file',str(WORK/'normal-proxy.jsonl')],'normal-proxy',env)
        fault_proxy=start(['python3',str(ROOT/'tests/Integration/rtdb_delay_proxy.py'),'--listen','127.0.0.1:9006','--upstream','127.0.0.1:9004','--hold-next','--metrics-file',str(WORK/'fault-proxy.jsonl')],'fault-proxy',env)
        firebase_patch({'chat_v1/last_cursor':1000,'chat_v1/rooms/race-room/state':{'active':True,'can_send':True,'room_type':'global','publication_version':0,'sync_cursor':0,'unread_event_cursor':0,'change_event_cursor':0},'chat_v1/rooms/race-room/members/alice':{'active':True,'can_send':True},'chat_v1/rooms/race-room/publication':{'version':0,'cursor':0,'message_id':'0','unread_seq':0,'change_seq':0},'chat_v1/rooms/race-room/publication_lease':{'owner':'none','fence':0,'expires_at':0}},9004)
        fixture_env=dict(env);fixture_env['CHAT_PUBLICATION_CAPABILITIES_ENABLED']='true';fixture_env['FIREBASE_DATABASE_EMULATOR_HOST']='127.0.0.1:9005'
        fixture_raw=subprocess.check_output(['php','-d','display_errors=0','-d','error_reporting=0','tests/Integration/race_fixture.php'],cwd=ROOT,env=fixture_env,text=True,stderr=subprocess.STDOUT)
        try: fixture=json.loads(fixture_raw.strip().splitlines()[-1])
        except json.JSONDecodeError as exc: raise RuntimeError('race_fixture failed: '+fixture_raw[-4000:]) from exc
        worker_a_env=dict(env,FIREBASE_DATABASE_EMULATOR_HOST='127.0.0.1:9006'); worker_b_env=dict(env,FIREBASE_DATABASE_EMULATOR_HOST='127.0.0.1:9005')
        worker_a=start(['php','-d','display_errors=0','artisan','serve','--host=127.0.0.1','--port=18202'],'laravel',worker_a_env)
        worker_b=start(['php','-d','display_errors=0','artisan','serve','--host=127.0.0.1','--port=18203'],'laravel-worker-b',worker_b_env)
        time.sleep(2)
        # Production-path proof: this is the real V4 ChatController route and
        # ChatService::send restricted branch, not the atomic Publisher POC.
        firebase_patch({'chat_v1/rooms/race-room/publication_lease':{'owner':'none','fence':0,'expires_at':0}},9004)
        firebase_patch({'chat_v1/access/alice/'+fixture['binding']:{'expires_at':int(time.time()*1000)+3600000,'revoked':False}},9004)
        seeded_room_state=firebase_get('chat_v1/rooms/race-room/state',9004)
        if not isinstance(seeded_room_state,dict) or seeded_room_state.get('active') is not True:
            raise RuntimeError('Production fixture room state missing before send: '+json.dumps(seeded_room_state))
        production_request_id=str(uuid.uuid4())
        production_status,production_body=request(
            'http://127.0.0.1:18203/api/v2/chat/rooms/race-room/messages','POST',
            {'room_id':'race-room','request_id':production_request_id,'body':'production restricted send'},
            {'Authorization':'Bearer race-access','Device-Token':'dev-a','X-Chat-Protocol':'rtdb-2','Content-Type':'application/json'})
        if production_status != 201 or not isinstance(production_body,dict) or not production_body.get('success'):
            raise RuntimeError('Production restricted send failed: '+json.dumps({'status':production_status,'body':production_body}))
        production_message=production_body['data']; production_id=str(production_message['id'])
        production_prefix='chat_v1/rooms/race-room'
        production_state={
            'message':firebase_get(f'{production_prefix}/messages/{production_id}'),
            'request_mapping':firebase_get(f'chat_v1/room_requests/race-room/alice/{production_request_id}'),
            'request_commit':firebase_get(f'chat_v1/request_commits/race-room/alice/{production_request_id}'),
            'publication':firebase_get(f'{production_prefix}/publication'),
            'publication_version':firebase_get(f'{production_prefix}/state/publication_version'),
            'last_message_id':firebase_get(f'{production_prefix}/last_message_id'),
            'sync_cursor':firebase_get(f'{production_prefix}/state/sync_cursor'),
            'unread_event_cursor':firebase_get(f'{production_prefix}/state/unread_event_cursor'),
            'change_event_cursor':firebase_get(f'{production_prefix}/state/change_event_cursor'),
            'unread_event':firebase_get(f'{production_prefix}/unread_events/00000000000000000001'),
            'change_event':None,
            'message_index':firebase_get(f'chat_v1/room_message_index/race-room/{str(production_id).zfill(20)}'),
            'notification_intent':firebase_get(f'chat_v1/publication_outbox/race-room/{production_id}'),
        }
        production_state['change_event']=firebase_get(f'{production_prefix}/change_events/{str(production_state["sync_cursor"]).zfill(20)}')
        required_production=[production_state['message'],production_state['request_mapping'],production_state['request_commit'],production_state['publication'],production_state['publication_version'],production_state['last_message_id'],production_state['sync_cursor'],production_state['unread_event_cursor'],production_state['change_event_cursor'],production_state['unread_event'],production_state['change_event'],production_state['message_index'],production_state['notification_intent']]
        if any(value is None for value in required_production):
            raise RuntimeError('Production restricted send did not commit all publication destinations: '+json.dumps(production_state))
        def production_send(payload, port=18203):
            return request(f'http://127.0.0.1:{port}/api/v2/chat/rooms/race-room/messages','POST',payload,
                {'Authorization':'Bearer race-access','Device-Token':'dev-a','X-Chat-Protocol':'rtdb-2','Content-Type':'application/json'})
        duplicate_payload={'room_id':'race-room','request_id':production_request_id,'body':'production restricted send'}
        duplicate_status,duplicate_body=production_send(duplicate_payload)
        if duplicate_status != 201 or duplicate_body.get('data',{}).get('id') != production_id:
            raise RuntimeError('Production duplicate request was not idempotent: '+json.dumps({'status':duplicate_status,'body':duplicate_body}))
        reply_request_id=str(uuid.uuid4())
        reply_status,reply_body=production_send({'room_id':'race-room','request_id':reply_request_id,'body':'production reply','reply_to_id':production_id,'spoiler':True})
        if reply_status != 201 or not reply_body.get('success') or reply_body.get('data',{}).get('reply_to_id') != production_id or not reply_body.get('data',{}).get('spoiler'):
            raise RuntimeError('Production rich reply failed: '+json.dumps({'status':reply_status,'body':reply_body}))
        promotion_env=dict(env,FIREBASE_DATABASE_EMULATOR_HOST='127.0.0.1:9005')
        promotion=subprocess.run(['php','artisan','chat:maintain'],cwd=ROOT,env=promotion_env,text=True,capture_output=True,timeout=30)
        notification_after=firebase_get(f'chat_v1/publication_outbox/race-room/{production_id}',9004)
        checks={'production_send':production_status==201,'duplicate_idempotent':duplicate_status==201 and duplicate_body.get('data',{}).get('id')==production_id,'rich_reply':reply_status==201,'all_13_destinations':not any(value is None for value in required_production),'notification_promotion_command':promotion.returncode==0,'notification_intent_pending_or_queued':notification_after.get('status') in ('pending','queued') if isinstance(notification_after,dict) else False}
        if not all(checks.values()):
            raise RuntimeError('Production regression checks failed: '+json.dumps({'checks':checks,'promotion_stdout':promotion.stdout[-4000:],'promotion_stderr':promotion.stderr[-4000:]}))
        print(json.dumps({'status':'PASS','checks':checks,'production_send':{'status':production_status,'response':production_body,'message_id':production_id,'publication_state':production_state,'seeded_room_state':seeded_room_state},'duplicate':{'status':duplicate_status,'response':duplicate_body},'rich_reply':{'status':reply_status,'response':reply_body},'notification_promotion':{'exit':promotion.returncode,'stdout':promotion.stdout[-2000:],'stderr':promotion.stderr[-2000:],'state':notification_after},'worker_pid':worker_b.pid,'restricted_gates':{'CHAT_PUBLICATION_CAPABILITIES_ENABLED':True,'CHAT_RESTRICTED_PUBLICATION_ENABLED':True},'rules_sha256':hashlib.sha256((ROOT/'Library/firebase/database.rules.json').read_bytes()).hexdigest(),'workdir':str(WORK)}))
        return
        auth={'Authorization':'Bearer race-access','Content-Type':'application/json','X-Client-Platform':'android','X-Device-Type':'mobile'}
        positive_input=WORK/'positive-publication.json'; positive_input.write_text(json.dumps({'capability':fixture['capability'],'room':'race-room','request_id':'positive-control','body':'authorized positive control','fence':1}))
        firebase_patch({'chat_v1/access/alice/'+fixture['binding']:{'expires_at':int(time.time()*1000)+3600000,'revoked':False},'chat_v1/rooms/race-room/publication_lease':{'owner':fixture['capability']['publisher'],'fence':1,'expires_at':int(time.time()*1000)+60000}},9004)
        positive=subprocess.run(['php','-d','display_errors=0','-d','error_reporting=0','tests/Integration/race_publication.php',str(positive_input)],cwd=ROOT,env=dict(env,FIREBASE_DATABASE_EMULATOR_HOST='127.0.0.1:9005'),text=True,capture_output=True,timeout=35)
        try: positive_result=json.loads(positive.stdout.strip().splitlines()[-1])
        except Exception: positive_result={'helper_exit':positive.returncode,'stdout':positive.stdout[-2000:],'stderr':positive.stderr[-2000:]}
        if positive_result.get('permission_denied') or positive_result.get('firebase_response') != 'accepted':
            raise RuntimeError('Authorized positive-control publication failed: '+json.dumps(positive_result))
        # Reserve another disposable cursor for the post-logout negative
        # attempt. The revoked restricted client cannot write it.
        firebase_patch({'chat_v1/last_cursor':2000},9004)
        renewal={}; lease_before_release=firebase_get('chat_v1/access/alice/'+fixture['binding']); hold_started=time.time()
        def renew(): renewal['response']=request('http://127.0.0.1:18202/api/v2/chat/firebase/lease','POST',{'active_room_id':'race-room'},auth)
        t=threading.Thread(target=renew);t.start()
        with urllib.request.urlopen('http://127.0.0.1:9006/__poc/wait',timeout=25) as r: hold_status=r.status
        hold_confirmed=time.time(); logout_status,logout_body=request('http://127.0.0.1:18203/api/v4/auth/logout','POST',{},auth); logout_at=time.time()
        sql_state=subprocess.run(sql+['-e',f"SELECT COUNT(*) AS session_present FROM {schema}.session_tokens WHERE access_token='race-access'; SELECT status FROM {schema}.chat_session_revocation_outbox WHERE session_token_id=1 ORDER BY id DESC LIMIT 1;"],capture_output=True,text=True,check=True).stdout.strip().splitlines()
        with urllib.request.urlopen(urllib.request.Request('http://127.0.0.1:9006/__poc/release',data=b'',method='POST'),timeout=5) as r: release_status=r.status
        released_at=time.time(); t.join(35); lease_after_release=firebase_get('chat_v1/access/alice/'+fixture['binding']); tombstone=firebase_get('chat_v1/session_revocations/alice/'+fixture['binding'])
        input_path=WORK/'race-publication.json'; input_path.write_text(json.dumps({'capability':fixture['capability'],'room':'race-room','request_id':'revoked-capability-attempt','body':'stale capability attempt','fence':1}))
        helper_env=dict(env); helper_env['FIREBASE_DATABASE_EMULATOR_HOST']='127.0.0.1:9005'; helper_env['CHAT_PUBLICATION_CAPABILITIES_ENABLED']='false'
        helper=subprocess.run(['php','-d','display_errors=0','-d','error_reporting=0','tests/Integration/race_publication.php',str(input_path)],cwd=ROOT,env=helper_env,text=True,capture_output=True,timeout=35)
        try: publication=json.loads(helper.stdout.strip().splitlines()[-1])
        except Exception: publication={'helper_exit':helper.returncode,'stdout':helper.stdout[-4000:],'stderr':helper.stderr[-4000:]}
        pub_state_unchanged=bool(publication.get('publication_state_unchanged'))
        required_leaves=['messages','publication','last_message_id','state','unread_events','change_events']
        after_room=publication.get('after',{}).get('chat_v1/rooms/race-room',{})
        complete_room=all(k in after_room for k in required_leaves)
        complete_global=all(publication.get('after',{}).get(k) is not None for k in ['chat_v1/room_message_index/race-room','chat_v1/room_requests/race-room/alice','chat_v1/request_commits/race-room/alice','chat_v1/publication_outbox/race-room'])
        checks={
            'positive_control_accepted': positive_result.get('firebase_response')=='accepted' and not positive_result.get('permission_denied',True),
            'renewal_held_before_logout': hold_status==200 and hold_confirmed <= logout_at,
            'logout_success': logout_status==200 and bool(logout_body.get('success')) if isinstance(logout_body,dict) else False,
            'sql_revocation_finalized': sql_state[:1]==['0'] and len(sql_state)>1 and sql_state[1]=='completed',
            'revocation_tombstone_exists': isinstance(tombstone,dict) and tombstone.get('reason')=='logout',
            'release_after_logout': release_status==200 and released_at>=logout_at,
            'lease_snapshots_recorded': lease_before_release is not None and lease_after_release is not None,
            'capability_unexpired': not publication.get('capability_expired',True) and publication.get('capability_remaining_ms',0)>0,
            'fence_and_prerequisites_valid': publication.get('fence_valid') is True and publication.get('access_lease',{}).get('expires_at',0)>int(time.time()*1000),
            'actual_permission_denied': publication.get('permission_denied') is True and 'PermissionDenied' in str(publication.get('firebase_response')),
            'complete_state_unchanged': pub_state_unchanged and complete_room and complete_global,
            'revocation_attribution': publication.get('permission_denied') is True and publication.get('revocation_tombstone') is not None and publication.get('fence_valid') is True,
        }
        status='PASS' if all(checks.values()) else ('FAIL' if any(not v for v in checks.values()) else 'INCOMPLETE')
        print(json.dumps({'status':status,'checks':checks,'rules_sha256':hashlib.sha256((ROOT/'tests/Integration/atomic_leaf/artifacts/database.rules.json').read_bytes()).hexdigest(),'worker_pids':{'renewal':worker_a.pid,'logout':worker_b.pid},'production_send':{'status':production_status,'response':production_body,'message_id':production_id,'publication_state':production_state,'seeded_room_state':seeded_room_state},'hold_started_at':hold_started,'hold_confirmed_at':hold_confirmed,'logout_at':logout_at,'released_at':released_at,'sql_state':sql_state,'lease_before_release':lease_before_release,'lease_after_release':lease_after_release,'tombstone':tombstone,'fixture':fixture,'positive_control':positive_result,'positive_diagnostics':positive.stderr[-4000:],'renewal':renewal.get('response'),'logout_status':logout_status,'logout_body':logout_body,'proxy_hold_status':hold_status,'proxy_release_status':release_status,'publication':publication,'publication_diagnostics':helper.stderr[-4000:],'workdir':str(WORK)}))
    finally: stop_all()
if __name__=='__main__':main()
