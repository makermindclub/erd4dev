import { test } from 'node:test';
import assert from 'node:assert/strict';
import { refreshRelationalConnections, applyDragEdgeGeometry } from '../../resources/js/erd/relational-connections.js';

test('a drop patches only changed edges and preserves their live identity and selection', () => {
    const edges = [{ id: 'a', source: 'one', target: 'two', sourceHandle: 'left', selected: true },
        { id: 'b', sourceHandle: 'right' }];
    const first = edges[0];
    const other = { ...edges[1] };
    applyDragEdgeGeometry({ getEdge: id => edges.find(edge => edge.id === id) }, [
        { id: 'a', sourceHandle: 'right', label: 'N:1' }, { id: 'deleted', sourceHandle: 'left' },
    ]);
    assert.equal(edges[0], first);
    assert.equal(first.sourceHandle, 'right');
    assert.equal(first.selected, true);
    assert.deepEqual(edges[1], other);
    assert.equal(edges.length, 2);
});

test('refreshing changed paths measures handles only for those edges', () => {
    const previousCss = globalThis.CSS;
    globalThis.CSS = { escape: value => value };
    try {
        const measured = [];
        const refreshed = [];
        const edges = ['e1', 'e2'].map((id, index) => ({
            id,
            type: 'smoothstep',
            source: `source-${id}`,
            sourceHandle: 'out',
            target: `target-${id}`,
            targetHandle: 'in',
            ...(index === 0 ? { markerEnd: 'arrow' } : {}),
        }));
        const paths = new Map(edges.map(edge => [edge.id, {
            d: null,
            getAttribute: () => null,
            setAttribute(name, value) { if (name === 'd') this.d = value; },
            parentElement: { querySelector: () => null },
        }]));
        const container = {
            getBoundingClientRect: () => ({ left: 0, top: 0 }),
            querySelector(selector) {
                const match = selector.match(/^\[data-flow-node-id="([^"]+)"\]$/);
                if (!match) return null;
                return {
                    querySelector: () => ({
                        dataset: { flowHandlePosition: 'right' },
                        getBoundingClientRect() {
                            measured.push(match[1]);
                            return { left: 10, top: 20, width: 8, height: 8 };
                        },
                    }),
                };
            },
        };
        const flow = {
            edges,
            viewport: { x: 0, y: 0, zoom: 1 },
            getEdge: id => edges.find(edge => edge.id === id),
            getEdgePathElement(id) {
                refreshed.push(id);
                return paths.get(id);
            },
        };

        refreshRelationalConnections(container, flow, null, new Set(['e1']));

        assert.deepEqual(refreshed, ['e1']);
        assert.deepEqual(measured, ['source-e1', 'target-e1']);
        assert.ok(paths.get('e1').d);
        assert.equal(paths.get('e2').d, null);
    } finally {
        if (previousCss === undefined) delete globalThis.CSS;
        else globalThis.CSS = previousCss;
    }
});

test('compact ports spread markers over the border and preserve clear Arrange corridors', () => {
    const previousCss = globalThis.CSS; globalThis.CSS = { escape: value => value };
    try {
        const nodes = [
            {id:'a',position:{x:0,y:0}}, {id:'b',position:{x:580,y:0}},
            {id:'c',position:{x:1160,y:0}}, {id:'d',position:{x:580,y:300}},
        ].map(n=>({...n,dimensions:{width:380,height:96},data:{viewMode:'compact',columns:[]}}));
        const edges = [['a','b'],['c','b'],['d','b']].map(([source,target],i)=>({id:`e${i}`,source,target,type:'smoothstep',
            markerStart:{type:'cf-zero-many'},markerEnd:{type:'cf-one-one'},data:{fromColumnId:'fk',toColumnId:'pk'}}));
        const paths = new Map(edges.map(e=>[e.id,{getAttribute:()=>'',setAttribute(){},parentElement:{querySelector:()=>null}}]));
        const container = {getBoundingClientRect:()=>({left:0,top:0}),querySelector:()=>null};
        const flow={nodes,edges,viewport:{x:0,y:0,zoom:1},getEdgePathElement:id=>paths.get(id)};
        refreshRelationalConnections(container,flow);
        const ends=edges.map(e=>flow._erdRoutes.get(e.id).points.at(-1));
        for(let i=0;i<ends.length;i++)for(let j=i+1;j<ends.length;j++)assert.ok(Math.hypot(ends[i].x-ends[j].x,ends[i].y-ends[j].y)>=32,'markers need separate ports');
        for(const route of flow._erdRoutes.values()) {
            assert.ok(!route.fallback);
            const p=route.points;
            assert.ok(Math.hypot(p[1].x-p[0].x,p[1].y-p[0].y)>=48);
            assert.ok(Math.hypot(p.at(-1).x-p.at(-2).x,p.at(-1).y-p.at(-2).y)>=48);
        }
    } finally { if(previousCss===undefined)delete globalThis.CSS;else globalThis.CSS=previousCss; }
});
