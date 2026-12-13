import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright';
const browser=await chromium.launch({args:['--no-sandbox']});
const base=process.argv[2]??'http://127.0.0.1:18080';
try {
 const page=await browser.newPage({viewport:{width:1440,height:1000}});page.setDefaultTimeout(20000);
 const errors=[];page.on('pageerror',e=>errors.push(e.message));
 const results=[];
 for(const format of ['SQL','JSON']) {
  await page.goto(base+'/erd');
  await page.evaluate(dark=>window.setErdTheme(dark?'dark':'light'),format==='JSON');await page.getByRole('button',{name:format,exact:true}).click();
  if(format==='SQL') await page.locator('select[wire\\:model="importDialect"]').selectOption('sqlite');
  const data=format==='SQL'?readFileSync('tests/Fixtures/scalable-visualization.sql'):Buffer.from(JSON.stringify({...JSON.parse(readFileSync('tests/Fixtures/relational-model.json','utf8')),warnings:['A test import notice <safe>']}));
  await page.getByLabel('Project '+format+' file',{exact:true}).setInputFiles({name:'schema.'+format.toLowerCase(),mimeType:'text/plain',buffer:data});
  const picker=page.getByRole('region',{name:'Initial canvas tables'});await picker.waitFor();
  const total=await picker.locator('input[type=checkbox]').count();assert.ok(total>1);
  await picker.getByRole('button',{name:'Clear',exact:true}).click();
  await page.getByRole('button',{name:'Create imported project',exact:true}).click();
  await page.getByRole('alert').filter({hasText:'Choose at least one table'}).waitFor();
  await picker.locator('input[type=checkbox]').first().check();
  await picker.getByLabel('Initial table group name').fill('File focus');
  await page.screenshot({path:'/tmp/erd-file-picker-'+format.toLowerCase()+'.png'});
  await page.getByRole('button',{name:'Create imported project',exact:true}).click();
  await page.waitForURL('**/erd/boards/relational/*');
  await page.waitForFunction(()=>document.querySelectorAll('[data-flow-node-id]').length===1);
  const modal=page.getByRole('dialog',{name:'Model information',exact:true});
  assert.equal(await modal.isVisible(),false);
  const canvas=await page.locator('.flow-container').boundingBox();assert.ok(canvas.y<200,'notes no longer consume canvas space');
  await page.getByRole('button',{name:'Model information and notices',exact:true}).click();await modal.waitFor();
  assert.ok((await modal.innerText()).includes('Independent model'));
  await page.screenshot({path:'/tmp/erd-model-notices-'+format.toLowerCase()+'.png'});
  if(format==='JSON') assert.ok((await modal.innerText()).includes('A test import notice <safe>'));
  await page.keyboard.press('Escape');await modal.waitFor({state:'hidden'});
  assert.equal(await page.getByRole('button',{name:'Model information and notices',exact:true}).evaluate(el=>el===document.activeElement),true);
  await page.getByRole('button',{name:'Model information and notices',exact:true}).click();
  await page.getByRole('button',{name:'Close model information',exact:true}).click();await modal.waitFor({state:'hidden'});
  assert.ok(await page.locator('.rel-related-toggle').count()>0,'outside relationships are waiting to be revealed');
  await page.screenshot({path:'/tmp/erd-file-'+format.toLowerCase()+'.png'});
  results.push({format,total,loaded:1,noticesPopup:true});
 }
 assert.deepEqual(errors,[]);console.log(JSON.stringify({results,errors}));
} finally {await browser.close();}
