#!/usr/bin/env python3
"""Bounded snapshot of synthetic demo data for local emulator heap changes only.
Not a publisher operation. Never deletes a record; restore uses create/replace leaves in
an empty/restarted demo instance. Large messages collections are paged by cursor.
"""
import argparse,hashlib,json
from pathlib import Path
from client import DB

def export(path):
 db=DB();count=0;digest=hashlib.sha256()
 with path.open('w') as out:
  def write(key,value):
   nonlocal count
   line=json.dumps({'path':key,'value':value},sort_keys=True,separators=(',',':'))+'\n';out.write(line);digest.update(line.encode());count+=1
  for top in db.get('',{'shallow':'true'}) or {}:
   if top!='chat_v1':write(top,db.get(top));continue
   for field in db.get('chat_v1',{'shallow':'true'}) or {}:
    if field!='rooms':write('chat_v1/'+field,db.get('chat_v1/'+field));continue
    for room in db.get('chat_v1/rooms',{'shallow':'true'}) or {}:
     r='chat_v1/rooms/'+room
     for child in db.get(r,{'shallow':'true'}) or {}:
      p=r+'/'+child
      if child!='messages':write(p,db.get(p));continue
      after=-1
      while True:
       rows=db.get(p,{'orderBy':'"cursor"','startAt':json.dumps(after+1),'limitToFirst':1000}) or {}
       items=[(str(i),row) for i,row in enumerate(rows) if row is not None] if isinstance(rows,list) else list(rows.items())
       if not items:break
       for mid,row in items:write(p+'/'+mid,row)
       next_cursor=max(row['cursor'] for _,row in items);assert next_cursor>after;after=next_cursor
 print(json.dumps({'rows':count,'sha256':digest.hexdigest(),'file':str(path),'bytes':path.stat().st_size}))
def restore(path):
 db=DB();batch={};count=0
 for line in path.open():
  item=json.loads(line);batch[item['path']]=item['value'];count+=1
  if len(batch)>=500:assert db.patch(batch)==200;batch={}
 if batch:assert db.patch(batch)==200
 print(json.dumps({'restored_rows':count,'file':str(path)}))
if __name__=='__main__':
 p=argparse.ArgumentParser();p.add_argument('mode',choices=['export','restore']);p.add_argument('file',type=Path);a=p.parse_args();(export if a.mode=='export' else restore)(a.file)
