import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createInspectionController, placeInspectionCard} from '../../resources/js/erd/relational-inspection.mjs';

test('hover has intent delay, survives moving within the same relation and never tracks the cursor',()=>{
 let pending, cancelled=0;const shown=[];
 const c=createInspectionController({show:(id,pinned)=>shown.push([id,pinned]),hide:()=>shown.push(['hidden']),schedule:fn=>{pending=fn;return 1;},cancel:()=>{cancelled++;}});
 c.enter('a');assert.deepEqual(shown,[]);pending();assert.deepEqual(shown,[['a',false]]);
 c.enter('a');assert.equal(shown.length,1);
 c.leave('a','a');assert.equal(shown.length,1);
 c.enter('b');c.leave('b');assert.ok(cancelled>0);
 c.select('a');assert.deepEqual(shown.at(-1),['a',true]);
 c.leave('a');assert.deepEqual(shown.at(-1),['a',true]);
 c.clear();assert.deepEqual(shown.at(-1),['hidden']);c.destroy();
});

test('inspection card is clamped and anchored, with space reserved away from the hovered label',()=>{
 const p=placeInspectionCard({left:950,right:1000,top:760,bottom:780},{width:320,height:180},{width:1024,height:800});
 assert.ok(p.left>=12&&p.left+320<=1012);assert.ok(p.top>=12&&p.top+180<=788);
 assert.ok(p.top+180<760,'the card moves above a bottom-edge label');
});

test('rapid crossings cancel pending hovers and teardown cancels deferred work',()=>{
 const tasks=new Map();let next=0;const shown=[];let hidden=0;
 const c=createInspectionController({show:(id,pinned)=>shown.push([id,pinned]),hide:()=>hidden++,schedule:fn=>{tasks.set(++next,fn);return next;},cancel:id=>tasks.delete(id)});
 c.enter('a');c.enter('b');assert.equal(tasks.size,1);
 const [taskId,run]=[...tasks][0];tasks.delete(taskId);run();
 assert.deepEqual(shown,[['b',false]]);
 c.select('a');c.enter('b');assert.deepEqual(shown.at(-1),['a',true]);
 c.clear();c.enter('a');c.destroy();assert.equal(tasks.size,0);assert.ok(hidden>0);
});
