"""Generate explicit legacy model mappings from the reviewed Prisma schema; no database access."""
from pathlib import Path
import re,json
root=Path(__file__).resolve().parents[2];target=root/'laravel';schema=(root/'prisma/schema.prisma').read_text()
models=dict(re.findall(r'^model (\w+) \{([\s\S]*?)^}',schema,re.M));enums=dict(re.findall(r'^enum (\w+) \{([\s\S]*?)^}',schema,re.M));registry={}
for name,body in enums.items():
 values=re.findall(r'^\s+(\w+)\s*$',body,re.M)
 (target/'app/Enums'/f'{name}.php').write_text('<?php\n\nnamespace App\\Enums;\n\nenum '+name+': string\n{\n'+''.join(f"    case {v} = '{v}';\n" for v in values)+'}\n')
for name,body in models.items():
 fields=[];relations=[];pk=[];casts={}
 for line in body.splitlines():
  m=re.match(r'\s*(\w+)\s+([\w]+)(\[\]|\?)?\s*(.*)',line)
  if not m:continue
  key,typ,suffix,attrs=m.groups()
  if typ in models:
   rel={'field':key,'model':typ,'many':suffix=='[]'}
   rm=re.search(r'fields:\s*\[([^]]+)\],\s*references:\s*\[([^]]+)\]',attrs)
   if rm:rel.update(foreign=rm[1].strip(),owner=rm[2].strip())
   relations.append(rel);continue
  fields.append({'name':key,'type':typ,'array':suffix=='[]','nullable':suffix=='?','attributes':attrs})
  if '@id' in attrs:pk=[key]
  if suffix=='[]':casts[key]='PostgresTextArray::class'
  elif typ=='Json':casts[key]='JsonValue::class'
  elif typ=='DateTime':casts[key]="'immutable_datetime'"
  elif typ=='Boolean':casts[key]="'boolean'"
  elif typ=='Int':casts[key]="'integer'"
  elif typ=='Float':casts[key]="'float'"
  elif typ=='Decimal':
   scale=re.search(r'@db.Decimal\(\d+,\s*(\d+)\)',attrs);casts[key]="'decimal:"+(scale[1] if scale else '4')+"'"
 compound=re.search(r'@@id\(\[([^]]+)\]',body)
 if compound:pk=[x.strip() for x in compound[1].split(',')]
 registry[name]={'primary_key':pk,'fields':fields,'relations':relations}
 imports='use App\\Casts\\JsonValue;\nuse App\\Casts\\PostgresTextArray;\n'
 parent='LegacyCompositeModel' if len(pk)>1 else 'LegacyModel'
 text='<?php\n\nnamespace App\\Models;\n\n'+imports+'\nclass '+name+' extends '+parent+'\n{\n'+f"    protected $table = '{name}';\n"
 if len(pk)==1:text+=f"    protected $primaryKey = '{pk[0]}';\n"
 else:text+='    public const KEY_COLUMNS = '+str(pk).replace('"',"'")+';\n'
 keys=[f['name'] for f in fields];text+='    public const CREATED_AT = '+("'createdAt'" if 'createdAt' in keys else 'null')+';\n';text+='    public const UPDATED_AT = '+("'updatedAt'" if 'updatedAt' in keys else 'null')+';\n'
 if 'createdAt' not in keys and 'updatedAt' not in keys:text+='    public $timestamps = false;\n'
 if name=='AdminUser':text+="    protected $hidden = ['passwordHash'];\n"
 if casts:text+='\n    protected function casts(): array\n    {\n        return [\n'+''.join(f"            '{k}' => {v},\n" for k,v in casts.items())+'        ];\n    }\n'
 for rel in relations:
  if 'foreign' in rel:
   text+=f"\n    public function {rel['field']}(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo\n    {{\n        return $this->belongsTo({rel['model']}::class, '{rel['foreign']}', '{rel['owner']}');\n    }}\n"
  else:
   # Match inverse only when unambiguous; named paired edges are explicit below.
   inverses=[x for x in re.findall(r'^\s*(\w+)\s+'+name+r'\??\s+@relation\([^\n]*fields:\s*\[([^]]+)\][^\n]*references:\s*\[([^]]+)\]',models[rel['model']],re.M)]
   if len(inverses)==1:
    _,foreign,owner=inverses[0];method='hasMany' if rel['many'] else 'hasOne';rtype='HasMany' if rel['many'] else 'HasOne'
    text+=f"\n    public function {rel['field']}(): \\Illuminate\\Database\\Eloquent\\Relations\\{rtype}\n    {{\n        return $this->{method}({rel['model']}::class, '{foreign.strip()}', '{owner.strip()}');\n    }}\n"
 # Named self/dual relations are deliberately mapped instead of guessing foreign keys.
 overrides={'Author':{'articles':('Content','authorId'),'reviewed':('Content','reviewerId')},'Product':{'relatedFrom':('ProductRelation','fromId'),'relatedTo':('ProductRelation','toId'),'evidenceRelationsFrom':('ProductEvidenceRelation','fromId'),'evidenceRelationsTo':('ProductEvidenceRelation','toId')},'Content':{'relatedFrom':('RelatedContent','fromId'),'relatedTo':('RelatedContent','toId')}}
 for field,(related,foreign) in overrides.get(name,{}).items():
  text+=f"\n    public function {field}(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany\n    {{\n        return $this->hasMany({related}::class, '{foreign}', 'id');\n    }}\n"
 if name=='AdminUser':
  text=text.replace('class AdminUser extends LegacyModel','class AdminUser extends LegacyModel implements \\Illuminate\\Contracts\\Auth\\Authenticatable').replace("    protected $table = 'AdminUser';","    use \\Illuminate\\Auth\\Authenticatable;\n    use \\Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\n\n    public function getAuthPasswordName(): string { return 'passwordHash'; }\n    public function getRememberTokenName(): string { return ''; }\n\n    protected $table = 'AdminUser';")
 text+='}\n';(target/'app/Models'/f'{name}.php').write_text(text)
(target/'database/schema/model-map.json').write_text(json.dumps(registry,indent=2))
print('Generated',len(models),'model mappings and',len(enums),'enums')
