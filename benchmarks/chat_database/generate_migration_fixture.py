#!/usr/bin/env python3
"""Generate synthetic JSON in a separate process, one row at a time (no transcript list)."""
import json,sys
from pathlib import Path
out=Path(sys.argv[1]);out.mkdir(parents=True,exist_ok=True)
count=int(sys.argv[2]) if len(sys.argv)>2 else 100000
for platform in ['android','ios']:
    path=out/(platform+'-migration.json')
    with path.open('w') as f:
        f.write('{"'+('rooms' if platform=='android' else 'histories')+'":{"global":{')
        metadata=({'room_id':'global','has_older':False,'has_newer':False,'latest_message_id':str(count),'ranges':[[1,count]]} if platform=='android' else {'roomID':'global','hasOlder':False,'hasNewer':False,'latestMessageID':str(count),'ranges':[[1,count]]})
        f.write(json.dumps(metadata,ensure_ascii=False,separators=(',',':'))[1:-1]+',"messages":[')
        for i in range(1,count+1):
            if i>1:f.write(',')
            row={'id':str(i),'room_id':'global','user_id':'sender-'+str(i%17),'request_id':'synthetic-'+str(i),'display_name':'Synthetic Viewer '+str(i%17),'body':'A synthetic chat message about this movie. '*7,'spoiler':False,'deleted':False,'created_at':'2026-12-04T10:20:30Z','cursor':i*10,'revision':5,'reactions':[{'emoji':'👍','count':3},{'emoji':'❤️','count':2}],'my_reactions':['👍'],'reply_to_id':str(max(1,i-1)),'reply':{'id':str(max(1,i-1)),'user_id':'sender-2','display_name':'Synthetic Viewer 2','body':'Earlier synthetic message','spoiler':False,'deleted':False}}
            f.write(json.dumps(row,ensure_ascii=False,separators=(',',':')))
        f.write(']}},"metadata":{}}')
    print(path, path.stat().st_size)
