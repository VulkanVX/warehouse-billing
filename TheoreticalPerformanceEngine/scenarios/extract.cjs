// Optional maintenance command. The replay itself needs Python and PHP only.
// Evaluate just the repository's fixture and action declarations, never the demo UI.
const fs=require('node:fs'),vm=require('node:vm'),crypto=require('node:crypto'),path=require('node:path');
const html=fs.readFileSync(path.join(__dirname,'../../demo/index.html'),'utf8').replace(/\r\n/g,'\n');
const declarations=[
  html.slice(html.indexOf('const example=['),html.indexOf('const setting={from:')),
  html.slice(html.indexOf('const pay=(kind,id,amount,key)'),html.indexOf('// What happened, in one sentence.')),
  html.slice(html.indexOf("situations.unshift({group:'Recovery'"),html.indexOf(" window.addEventListener('pagehide'",html.indexOf("situations.unshift({group:'Recovery'")))
].join('\n');
const sourceHash=crypto.createHash('sha256').update(declarations).digest('hex');
const {example,situations}=vm.runInNewContext(
  "const Engine={nextDue:s=>'due'},later=(clock,m)=>'+'+m;\n"+declarations+
  "\n;({example,situations})", Object.create(null),{timeout:1000});
const resolve=a=>typeof a==='function'?a({link:'__CURSOR__'}):a;
const cases=situations.map(({why,when,start,clients,prepare=[],steps})=>({
  why,title:when??start,clients,steps:[...prepare,...steps].map(resolve)
}));
if(cases.length!==21||cases[0].why!=='ack')throw Error('Review changed demo inputs');
fs.writeFileSync(path.join(__dirname,'cases.json'),JSON.stringify({sourceHash,example,cases},null,2)+'\n');
