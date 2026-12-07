#!/usr/bin/env python3
import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
rules = json.loads((ROOT/'Library/firebase/database.rules.json').read_text())['rules']
rows = []
def walk(node, path=''):
    if not isinstance(node, dict): return
    for key in ('.read', '.write', '.validate', '.indexOn'):
        if key in node: rows.append({'path': path or '/', 'rule': key, 'value': node[key]})
    for key, value in node.items():
        if not key.startswith('.') and isinstance(value, dict): walk(value, path+'/'+key)
walk(rules)
out = ROOT/'tests/Integration/restricted_identity_artifacts/firebase-rules-grant-inventory.json'
out.write_text(json.dumps({'source':'Library/firebase/database.rules.json','rows':rows}, indent=2)+'\n')
print(json.dumps({'grants':sum(r['rule'] in ['.read','.write'] for r in rows), 'rows':len(rows), 'output':str(out)}))
