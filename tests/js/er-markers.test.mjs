import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

test('ER crowfoot markers retain semantics and padded proportions in every direction',()=>{
 const markers=new Map();
 const source=readFileSync(new URL('../../resources/js/erd/markers.js',import.meta.url),'utf8').replace(/^import .*;\n/,'');
 vm.runInNewContext(source,{registerMarker:(name,factory)=>markers.set(name,factory),console});
 assert.equal(markers.size,4);
 for(const [type,factory]of markers)for(const orient of ['auto-start-reverse','auto','0','90','180','270']){
  const svg=factory({id:'test',color:'#123456',orient});
  assert.match(svg,/viewBox="-40 -17 42 34"/);assert.match(svg,/markerWidth="42"/);assert.match(svg,/markerHeight="34"/);
  assert.match(svg,/markerUnits="userSpaceOnUse"/);assert.ok(svg.includes(`orient="${orient}"`));assert.match(svg,/stroke="#123456"/);
  assert.equal(svg.includes('<circle'),type.includes('zero'));assert.equal(svg.includes('<path'),type.endsWith('many'));
 }
});
