const {chromium}=require('playwright');
(async()=>{const b=await chromium.launch();const out={};
for(const w of [1440,390]){const p=await b.newPage({viewport:{width:w,height:900}});
await p.goto('http://localhost:8777/g/serving-perkins-ok.local.html',{waitUntil:'networkidle'});
await p.evaluate(async()=>{for(let y=0;y<document.body.scrollHeight;y+=500){scrollTo(0,y);await new Promise(r=>setTimeout(r,120))}});await p.waitForTimeout(1200);
out[w]=await p.evaluate(()=>[...document.querySelectorAll('.wd-ref-feature-rows figure')].slice(0,3).map((f,i)=>({row:i+1,imgs:[...f.querySelectorAll('img.wd-row-photo, img')].slice(0,2).map(im=>{const r=im.getBoundingClientRect(),c=getComputedStyle(im);return {cls:im.className,shown:c.display!=='none'&&r.width>0,w:Math.round(r.width),file:(im.currentSrc||im.src).split('/').pop().slice(0,14),complete:im.complete&&im.naturalWidth>0}})})));
await p.close()}
console.log(JSON.stringify(out,null,1));await b.close()})();
