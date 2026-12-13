import { test } from 'node:test';
import assert from 'node:assert/strict';
import { effectiveMode, visibleColumns, parallelGroups } from '../../resources/js/erd/table-view.mjs';

test('global mode, semantic hysteresis, explicit overrides and editing precedence', () => {
    const state = { defaultMode: 'compact', overrides: {}, semanticZoom: false };
    assert.equal(effectiveMode('a', state, 2), 'compact');
    state.semanticZoom = true;
    assert.equal(effectiveMode('a', state, 1), 'keys');
    assert.equal(effectiveMode('a', state, 1.21, 'keys'), 'keys');
    assert.equal(effectiveMode('a', state, 1.3, 'keys'), 'full');
    assert.equal(effectiveMode('a', state, .8, 'keys'), 'keys');
    state.overrides.a = 'full';
    assert.equal(effectiveMode('a', state, .2), 'full');
});

test('keys includes referenced unique and relational columns without mutating model', () => {
    const data = { columns: [{ id: 'id', name: 'id', key: 'PK' }, { id: 'uq', name: 'code', key: '' }, { id: 'x', name: 'extra', key: '' }], uniqueKeys: [['code']] };
    assert.deepEqual(visibleColumns(data, 'compact'), []);
    assert.deepEqual(visibleColumns(data, 'keys').map(c => c.id), ['id', 'uq']);
    assert.equal(visibleColumns(data, 'full').length, 3);
});

test('parallel grouping requires compatible direction and markers and retains individual members', () => {
    const a = { id: 'a', source: 'x', target: 'y', markerStart: { type: 'cf-zero-many' }, markerEnd: { type: 'cf-one-one' }, data: { description: 'first' } };
    const b = { ...a, id: 'b', data: { description: 'second' } };
    const c = { ...a, id: 'c', markerEnd: { type: 'cf-zero-one' } };
    const d = { ...a, id: 'd', source: 'y', target: 'x' };
    const groups = parallelGroups([d, c, b, a]);
    assert.equal(groups.get('a').length, 2);
    assert.equal(groups.get('b'), groups.get('a'));
    assert.equal(groups.get('c').length, 1);
    assert.equal(groups.get('d').length, 1);
});

test('estimated geometry honors modes and enum/unique rows', async () => {
    const { estimateDimensions } = await import('../../resources/js/erd/table-view.mjs');
    const data={columns:[{id:'a',name:'id',key:'PK',type:'integer'},{id:'b',name:'state',key:'',type:'enum'}],editable:true,uniqueKeys:[['id','state']]};
    assert.equal(estimateDimensions(data,'compact').height,96);
    assert.ok(estimateDimensions(data,'full').height>estimateDimensions(data,'keys').height);
    assert.equal(estimateDimensions({...data,editable:false},'full').height,estimateDimensions(data,'full').height-40);
});

test('Alpine table adapter reacts to modes, measures actual dimensions and cleans up', async () => {
    const names=['document','window','ResizeObserver','requestAnimationFrame','cancelAnimationFrame'];
    const previous=Object.fromEntries(names.map(n=>[n,globalThis[n]]));
    let factory,resize,raf,cancelled=false,disconnected=false;
    globalThis.document={addEventListener:(_,fn)=>fn()};
    globalThis.window={Alpine:{data:(name,fn)=>{factory=fn;}}};
    globalThis.ResizeObserver=class{constructor(fn){resize=fn;}observe(){}disconnect(){disconnected=true;}};
    globalThis.requestAnimationFrame=fn=>{raf=fn;return 1;};
    globalThis.cancelAnimationFrame=()=>{cancelled=true;};
    try{
        await import('../../resources/js/erd/table-view.mjs?adapter');
        const table=factory();const watched={};const events=[];
        table.node={id:'a',data:{columns:[{id:'id',name:'id',key:'PK'}]},dimensions:{width:380,height:96}};
        table.viewState={defaultMode:'compact',overrides:{}};
        table.$flow={nodes:Array(2)};
        table.$watch=(key,fn)=>{watched[key]=fn;};
        table.$dispatch=(name,payload)=>events.push([name,payload]);
        table.$el={querySelector:()=>({offsetWidth:380,offsetHeight:122})};
        table.setIndividualView=(id,mode)=>{table.viewState.overrides[id]=mode;};
        assert.equal(table.mode,'compact');assert.equal(table.estimatedHeight,96);assert.equal(table.columns.length,0);
        table.init();assert.equal(table.detailsVisible,true);raf();
        assert.equal(table.node.dimensions.height,122);assert.equal(events[0][0],'erd-node-resized');
        const measuredEvents=events.length;table.measure();raf();assert.equal(events.length,measuredEvents,'unchanged measurements must not enqueue redraws');
        table.toggle();assert.equal(table.mode,'full');assert.equal(table.columns.length,1);
        watched.mode('full');assert.equal(table.lastMode,'full');raf();
        table.toggle();assert.equal(table.mode,'compact');
        resize();table.destroy();assert.ok(cancelled);assert.ok(disconnected);
        table.$el.querySelector=()=>null;table.frame=null;table.measure();raf();
    }finally{for(const[n,v]of Object.entries(previous)){if(v===undefined)delete globalThis[n];else globalThis[n]=v;}}
});
