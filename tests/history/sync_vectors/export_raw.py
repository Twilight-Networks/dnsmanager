import json, vectors
out = []
for v in vectors.V:
    raw = v['facts'] if v['facts'] is not None else v['scn'].raw()
    out.append({'id': v['id'], 'deleted': raw['deleted'], 'raw': raw})
json.dump(out, open('raw.json', 'w', encoding='utf-8', newline='\n'), ensure_ascii=False)
print(len(out))
