import assert from 'node:assert/strict';
import {chromium} from 'playwright';
const browser=await chromium.launch({args:['--no-sandbox']});
try {
 const page=await browser.newPage({viewport:{width:1440,height:1000},acceptDownloads:true});const errors=[];page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(30000);
 await page.goto(process.argv[2]??'http://127.0.0.1:18080/erd/boards/relational/7');
 await page.waitForFunction(()=>document.querySelectorAll('[data-table-view]').length===5);
 await page.getByRole('button',{name:'Collapse All Tables',exact:true}).click();
 await page.getByRole('button',{name:'Arrange',exact:true}).first().click();await page.waitForTimeout(1500);
 const routeGeometry=(requireClear=false)=>{
  const canvas=document.querySelector('.flow-container'),flow=window.Alpine.$data(canvas);let intersections=0,invalid=0;
  const rects=flow.nodes.map(n=>({id:n.id,left:n.position.x,right:n.position.x+n.dimensions.width,top:n.position.y,bottom:n.position.y+n.dimensions.height}));
  for(const edge of flow.edges){const points=flow._erdRoutes?.get(edge.id)?.points??[];if(points.length<2)invalid++;
   for(let i=1;i<points.length;i++)for(const r of rects){const a=points[i-1],b=points[i];if(a.x===b.x?a.x>r.left&&a.x<r.right&&Math.max(a.y,b.y)>r.top&&Math.min(a.y,b.y)<r.bottom:a.y===b.y&&a.y>r.top&&a.y<r.bottom&&Math.max(a.x,b.x)>r.left&&Math.min(a.x,b.x)<r.right)intersections++;}
  }
  return requireClear ? intersections===0 && invalid===0 && flow._erdPendingEdgeCount===0 : {intersections,invalid,edges:flow.edges.length,loops:flow.edges.filter(e=>e.source===e.target).length};
 };
 const evaluateRoutes=()=>page.evaluate(routeGeometry);
 await page.waitForFunction(routeGeometry,true);
 const compact=await evaluateRoutes();assert.equal(compact.intersections,0);assert.equal(compact.invalid,0);assert.equal(compact.loops,2);
 await page.getByLabel('Group Parallel Relationships',{exact:true}).check();await page.waitForTimeout(500);
 const hidden=await page.evaluate(()=>[...document.querySelectorAll('.flow-edge-svg')].filter(s=>s.style.visibility==='hidden').length);assert.ok(hidden>=1);
 await page.getByLabel('Column names on edges',{exact:true}).check();await page.waitForTimeout(500);
 assert.ok((await page.locator('.flow-edge-label').allTextContents()).some(t=>t.includes('→')));
 await page.getByRole('combobox',{name:'Table View',exact:true}).selectOption('full');await page.waitForTimeout(1000);
 await page.getByRole('button',{name:'Arrange',exact:true}).first().click();await page.waitForTimeout(1500);
 await page.waitForFunction(routeGeometry,true);
 const full=await evaluateRoutes();assert.equal(full.intersections,0);assert.equal(full.invalid,0);
 await page.screenshot({path:'/tmp/erd-scalable-full.png'});
 await page.getByRole('button',{name:'Collapse All Tables',exact:true}).click();await page.waitForTimeout(800);
 // Changing zoom preserves an explicitly expanded table and avoids automatic Arrange.
 await page.locator('[data-table-view]').first().getByRole('button',{name:'Expand table',exact:true}).evaluate(el=>el.click());
 await page.getByLabel('Semantic Zoom',{exact:true}).check();
 const before=await page.evaluate(()=>JSON.stringify(window.Alpine.$data(document.querySelector('.flow-container')).nodes.map(n=>n.position)));
 await page.evaluate(()=>window.Alpine.$data(document.querySelector('.flow-container')).setViewport({x:20,y:20,zoom:.6}));await page.waitForTimeout(700);
 assert.equal(await page.locator('[data-table-view="full"]').count(),1);
 assert.equal(await page.evaluate(()=>JSON.stringify(window.Alpine.$data(document.querySelector('.flow-container')).nodes.map(n=>n.position))),before);
 await page.getByLabel('Semantic Zoom',{exact:true}).uncheck();await page.getByRole('button',{name:'Collapse All Tables',exact:true}).click();
 await page.getByRole('button',{name:'Arrange',exact:true}).first().click();await page.waitForTimeout(1200);
 const [download]=await Promise.all([page.waitForEvent('download'),page.evaluate(()=>{const button=document.createElement('button');document.querySelector('.relational-board').append(button);window.exportBoardImage(button,'png');})]);
 await download.saveAs('/tmp/erd-scalable-export.png');
 assert.deepEqual(errors,[]);console.log(JSON.stringify({compact,full,groupedHiddenEdges:hidden,semanticOverride:true,export:download.suggestedFilename(),errors}));
}finally{await browser.close();}
