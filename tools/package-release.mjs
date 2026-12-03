// Creates a standalone review artifact only. Never uploads, installs, changes a database or deploys.
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import crypto from 'node:crypto';
import {fileURLToPath} from 'node:url';
import {spawnSync} from 'node:child_process';

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const output=process.argv[2];
if(!output||!path.isAbsolute(output)||!output.endsWith('.tar.gz'))throw Error('Provide a new absolute private .tar.gz output path.');
const parent=fs.realpathSync(path.dirname(output));
for(const candidate of [path.join(root,'public'),path.resolve(root,'../public')]){if(!fs.existsSync(candidate))continue;const publicRoot=fs.realpathSync(candidate);if(parent===publicRoot||parent.startsWith(publicRoot+path.sep))throw Error('Public output is prohibited.');}
if(fs.existsSync(output)||fs.existsSync(output+'.manifest.json'))throw Error('Release output exists; refusing overwrite.');
if(!fs.existsSync(path.join(root,'public/build/manifest.json')))throw Error('Build assets before packaging.');
const inputs=['app','bootstrap','config','database','resources','routes','artisan','composer.json','composer.lock','package.json','package-lock.json','vite.config.js','README.md','OPERATIONS.md','tools/package-release.mjs','.env.example'];
const publicInputs=['index.php','favicon.ico','favicon.svg','favicon-32x32.png','favicon-48x48.png','apple-touch-icon.png','favicon-192x192.png','favicon-512x512.png','icon.svg','robots.txt','images','uploads','build'];
const stage=fs.mkdtempSync(path.join(os.tmpdir(),'petsmartinn-release-'));fs.chmodSync(stage,0o700);
const records=[];let archiveCreated=false,manifestCreated=false;
function copy(source,target,relative){const stat=fs.lstatSync(source);if(stat.isSymbolicLink())throw Error('Release input contains a symbolic link: '+relative);if(path.basename(source)==='.DS_Store')return;if(stat.isDirectory()){fs.mkdirSync(target,{recursive:true});for(const entry of fs.readdirSync(source).sort()){if(relative==='bootstrap/cache'&&entry!=='.gitignore')continue;copy(path.join(source,entry),path.join(target,entry),relative+'/'+entry);}return;}if(!stat.isFile())throw Error('Unsupported release input: '+relative);fs.mkdirSync(path.dirname(target),{recursive:true});fs.copyFileSync(source,target);fs.chmodSync(target,stat.mode&0o111?0o755:0o644);records.push({path:relative,bytes:stat.size,sha256:crypto.createHash('sha256').update(fs.readFileSync(source)).digest('hex')});}
try{
 for(const entry of inputs)copy(path.join(root,entry),path.join(stage,entry),entry);
 for(const entry of publicInputs)copy(path.join(root,'public',entry),path.join(stage,'public',entry),'public/'+entry);
 for(const entry of ['storage/app/private','storage/app/public','storage/framework/cache/data','storage/framework/sessions','storage/framework/views','storage/logs']){fs.mkdirSync(path.join(stage,entry),{recursive:true});fs.writeFileSync(path.join(stage,entry,'.gitignore'),'*\n!.gitignore\n');}
 records.sort((a,b)=>a.path.localeCompare(b.path,'en'));
 const manifest={purpose:'Owner review; not deployment approval',containsDatabase:false,containsEnvironmentSecrets:false,dependenciesIncluded:false,files:records};
 fs.writeFileSync(path.join(stage,'RELEASE-MANIFEST.json'),JSON.stringify(manifest,null,2));
 const handle=fs.openSync(output,'wx',0o600);archiveCreated=true;fs.closeSync(handle);
 const result=spawnSync('tar',['-czf',output,'-C',stage,'.'],{encoding:'utf8'});if(result.status!==0)throw Error('Archive creation failed: '+result.stderr);
 fs.chmodSync(output,0o600);const digest=crypto.createHash('sha256').update(fs.readFileSync(output)).digest('hex');
 fs.writeFileSync(output+'.manifest.json',JSON.stringify({...manifest,archiveSha256:digest,archiveBytes:fs.statSync(output).size},null,2),{flag:'wx',mode:0o600});manifestCreated=true;
 console.log(JSON.stringify({archive:output,sha256:digest,files:records.length,bytes:fs.statSync(output).size,deployed:false}));
}catch(error){if(manifestCreated)fs.unlinkSync(output+'.manifest.json');if(archiveCreated&&fs.existsSync(output))fs.unlinkSync(output);throw error;}finally{fs.rmSync(stage,{recursive:true,force:true});}
