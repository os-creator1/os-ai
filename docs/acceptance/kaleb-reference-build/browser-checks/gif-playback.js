const {chromium}=require('playwright');const fs=require('fs');
(async()=>{const b=await chromium.launch();const p=await b.newPage({viewport:{width:120,height:120}});
const data='data:image/gif;base64,'+fs.readFileSync(process.argv[2]).toString('base64');
await p.setContent(`<body style="margin:0;background:#fff"><img id=i src="${data}" width=40 height=40></body>`);
await p.waitForFunction(()=>document.getElementById('i').complete);
const t0=Date.now();let n=0;while(Date.now()-t0<2500){await p.screenshot({path:`/tmp/gf_${process.argv[3]}_${String(n++).padStart(3,'0')}.png`,clip:{x:0,y:0,width:40,height:40}});await p.waitForTimeout(30)}
console.log('shots',n);await b.close()})();
