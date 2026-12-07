#!/usr/bin/env python3
"""Build an isolated production-shaped Rules copy; never changes repository Rules."""
import json
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE / 'atomic_leaf'))
import rules
ART = HERE / 'restricted_identity_artifacts'
ART.mkdir(exist_ok=True)
value = rules.build()
serialized = json.dumps(value, sort_keys=True)
serialized = serialized.replace('poc_control/capabilities', 'chat_v1/publication_capabilities')
value = json.loads(serialized)
value['rules']['chat_v1']['publication_capabilities'] = {'$publisher': {'.read': False, '.write': False, '.validate': False}}
path = ART / 'database.rules.json'
path.write_text(json.dumps(value, indent=2) + '\n')
(ART / 'firebase.json').write_text(json.dumps({'database': {'rules': str(path.resolve())}, 'emulators': {'singleProjectMode': False, 'database': {'host': '127.0.0.1', 'port': 9014}, 'ui': {'enabled': False}, 'hub': {'host': '127.0.0.1', 'port': 4414}, 'logging': {'host': '127.0.0.1', 'port': 4514}}}, indent=2) + '\n')
print(path, path.stat().st_size)
