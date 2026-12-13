import assert from 'node:assert/strict';
import {chromium} from 'playwright';
import {execFileSync} from 'node:child_process';
import {mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
const temp=mkdtempSync(join(tmpdir(),'erd-table-selection-')),file=join(temp,'selected.sqlite');
execFileSync('python3',['-c',`import sqlite3,sys\nc=sqlite3.connect(sys.argv[1])\nc.executescript('CREATE TABLE people (id INTEGER PRIMARY KEY); CREATE TABLE companies (id INTEGER PRIMARY KEY, person_id INTEGER REFERENCES people(id)); CREATE TABLE cache (id INTEGER PRIMARY KEY);')\nc.close()`,file]);
const browser=await chromium.launch({args:['--no-sandbox']});
try{
 const page=await browser.newPage({viewport:{width:1280,height:1000}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.goto((process.argv[2]??'http://127.0.0.1:18080')+'/erd/import/database');
 await page.locator('[name=driver]').selectOption('sqlite');await page.locator('[name=sqlite_file]').setInputFiles(file);
 await page.getByRole('button',{name:'Load table list',exact:true}).click();
 await page.locator('#erd-table-options input').first().waitFor();
 assert.equal(await page.locator('#erd-table-options input').count(),2,'Laravel internals are omitted from the chooser');
 await page.locator('#erd-table-options input[value=people]').check();
 await page.locator('[name=name]').fill('Selected SQLite UX QA');
 await page.locator('[name=table_group_name]').fill('People');
 await page.getByRole('button',{name:'Import schema',exact:false}).click();await page.waitForURL('**/erd/boards/relational/*');
 await page.waitForFunction(()=>document.querySelectorAll('[data-flow-node-id]').length===1);
 await page.getByRole('button',{name:'Reveal related tables for people',exact:true}).click();
 await page.getByRole('button',{name:'Reveal companies',exact:true}).click();
 await page.waitForFunction(()=>document.querySelectorAll('[data-flow-node-id]').length===2);
 assert.deepEqual(errors,[]);console.log(JSON.stringify({tableCatalog:2,selectedTables:1,revealedTables:2,url:page.url(),errors}));
}finally{await browser.close();rmSync(temp,{recursive:true,force:true});}
