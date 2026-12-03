// Development-only isolated PostgreSQL. Uses the legacy workspace toolchain, never a production dependency.
import EmbeddedPostgres from '../../node_modules/embedded-postgres/dist/index.js';
import {mkdirSync,existsSync,readFileSync,writeFileSync,chmodSync} from 'node:fs';
import {resolve,dirname} from 'node:path';import {fileURLToPath} from 'node:url';import {randomBytes} from 'node:crypto';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');const runtime=resolve(root,'.runtime');mkdirSync(runtime,{recursive:true,mode:0o700});chmodSync(runtime,0o700);
const secretFile=resolve(runtime,'postgres-password');const password=existsSync(secretFile)?readFileSync(secretFile,'utf8'):randomBytes(24).toString('hex');if(!existsSync(secretFile))writeFileSync(secretFile,password,{mode:0o600});
const directory=resolve(runtime,'postgres');const pg=new EmbeddedPostgres({databaseDir:directory,user:'postgres',password,port:55440,persistent:true,postgresFlags:['-h','127.0.0.1'],onLog:()=>{},onError:()=>{}});
try{
 if(!existsSync(resolve(directory,'PG_VERSION')))await pg.initialise();
 await pg.start();const client=pg.getPgClient();await client.connect();
 for(const name of ['petsmartinn_laravel_dev','petsmartinn_laravel_test']){const found=await client.query('SELECT 1 FROM pg_database WHERE datname=$1',[name]);if(!found.rowCount)await pg.createDatabase(name);}
 await client.end();
 for(const [file,database] of [['.env','petsmartinn_laravel_dev'],['.env.testing','petsmartinn_laravel_test']]){
  const destination=resolve(root,file);if(existsSync(destination))continue;
  let env=readFileSync(resolve(root,'.env.example'),'utf8').replace('DB_PASSWORD=','DB_PASSWORD='+password).replace('DB_DATABASE=petsmartinn_laravel_dev','DB_DATABASE='+database);
  if(file==='.env.testing')env=env.replace('APP_ENV=local','APP_ENV=testing').replace('SESSION_DRIVER=database','SESSION_DRIVER=array').replace('CACHE_STORE=database','CACHE_STORE=array').replace('QUEUE_CONNECTION=database','QUEUE_CONNECTION=sync');
  writeFileSync(destination,env,{mode:0o600});
 }
 console.log('Isolated Laravel PostgreSQL running on 127.0.0.1:55440. Source database untouched.');
 let stopped=false;const stop=async()=>{if(stopped)return;stopped=true;await pg.stop();process.exit(0);};process.on('SIGINT',stop);process.on('SIGTERM',stop);setInterval(()=>{},30000);
}catch{console.error('Isolated PostgreSQL startup failed; no source database was used or initialized.');process.exitCode=1;}
