// usage: node pplx.mjs <tool> <queryFile> <outFile>   (drives the stdio MCP server by raw JSON-RPC)
import {spawn} from 'node:child_process'; import fs from 'node:fs';
const [tool,qf,out]=process.argv.slice(2);
const p=spawn('/home/vostrikov/projects/packages/perplexity-web-mcp/start.sh',['--timeout=600'],{stdio:['pipe','pipe','inherit']});
let buf='';const wait={};
p.stdout.on('data',d=>{buf+=d;let i;while((i=buf.indexOf('\n'))>=0){const l=buf.slice(0,i);buf=buf.slice(i+1);try{const m=JSON.parse(l);if(m.id&&wait[m.id])wait[m.id](m)}catch{}}});
const rpc=(id,method,params)=>new Promise(r=>{wait[id]=r;p.stdin.write(JSON.stringify({jsonrpc:'2.0',id,method,params})+'\n')});
await rpc(1,'initialize',{protocolVersion:'2024-11-05',capabilities:{},clientInfo:{name:'cli',version:'1'}});
p.stdin.write(JSON.stringify({jsonrpc:'2.0',method:'notifications/initialized'})+'\n');
const args=tool==='login'?{}:{query:fs.readFileSync(qf,'utf8')};
const r=await rpc(2,'tools/call',{name:tool,arguments:args});
fs.writeFileSync(out,(r.result?.content||[]).map(c=>c.text).join('\n')||JSON.stringify(r));
p.kill();process.exit(0);
