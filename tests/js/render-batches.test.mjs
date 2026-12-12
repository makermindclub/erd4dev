import { test } from 'node:test';
import assert from 'node:assert/strict';
import { renderNodesInBatches } from '../../resources/js/erd/render-batches.mjs';

function fixture(size, batchSize = 10) {
    const nodes = Array.from({ length: size }, (_, id) => ({ id }));
    const pending = new Map();
    const counts = [];
    let sequence = 0;
    const stop = renderNodesInBatches(() => nodes, count => counts.push(count), {
        batchSize,
        pauseMs: 0,
        schedule: fn => { pending.set(++sequence, fn); return sequence; },
        cancel: id => pending.delete(id),
    });
    const tick = () => {
        const [id, fn] = pending.entries().next().value;
        pending.delete(id);
        fn();
    };
    return { nodes, counts, pending, tick, stop };
}

test('large graphs yield between batches and preserve every original node', () => {
    const f = fixture(30);
    const original = [...f.nodes];
    assert.deepEqual(f.counts, []);
    f.tick(); assert.deepEqual(f.counts, [10]);
    f.tick(); assert.deepEqual(f.counts, [10, 20]);
    f.tick(); assert.deepEqual(f.counts, [10, 20, Infinity]);
    assert.equal(f.pending.size, 0);
    assert.deepEqual(f.nodes, original);
    f.nodes.forEach((node, index) => assert.equal(node, original[index]));
});
test('pauses after each ten nodes and cancels the pending pause on destroy', () => {
    const counts = [];
    let frame;
    let resume;
    const stop = renderNodesInBatches(() => Array(25), count => counts.push(count), {
        batchSize: 6,
        schedule: fn => { frame = fn; },
        cancel: () => {},
        schedulePause: (fn, delay) => { resume = fn; assert.equal(delay, 80); return 0; },
        cancelPause: id => { assert.equal(id, 0); resume = undefined; },
    });
    frame(); frame();
    assert.deepEqual(counts, [6, 10]);
    resume(); frame(); frame();
    assert.deepEqual(counts, [6, 10, 16, 20]);
    stop();
    assert.equal(resume, undefined);
});
test('partial batches, empty graphs and disabled batching complete', () => {
    for (const [size, batchSize, expected] of [[21, 10, [10, 20, Infinity]], [0, 10, [Infinity]], [30, 0, [Infinity]], [3, 10, [Infinity]]]) {
        const f = fixture(size, batchSize);
        while (f.pending.size) f.tick();
        assert.deepEqual(f.counts, expected);
    }
});
test('destroy cancels pending work, including frame id zero', () => {
    let cancelled;
    const stop = renderNodesInBatches(() => [{ id: 'a' }], () => assert.fail('published after destroy'), {
        schedule: () => 0, cancel: id => { cancelled = id; },
    });
    stop();
    assert.equal(cancelled, 0);
    const f = fixture(30);
    f.tick(); f.stop();
    assert.equal(f.pending.size, 0);
    assert.deepEqual(f.counts, [10]);
});
test('server additions and removals during loading use the live graph', () => {
    const f = fixture(20);
    f.tick();
    f.nodes.push(...Array.from({ length: 10 }, (_, id) => ({ id: id + 20 })));
    f.tick(); assert.equal(f.counts.at(-1), 20);
    f.nodes.splice(0, 20);
    f.tick(); assert.equal(f.counts.at(-1), Infinity);
    assert.equal(f.nodes.length, 10);
});

test('Alpine adapter exposes progress, completes, and reveals later additions', async () => {
    const previous = Object.fromEntries(['document', 'window', 'requestAnimationFrame', 'cancelAnimationFrame'].map(key => [key, globalThis[key]]));
    let factory;
    let callback;
    const events = [];
    globalThis.document = { addEventListener: (name, fn) => fn() };
    globalThis.window = { Alpine: { data: (name, fn) => { factory = fn; } } };
    globalThis.requestAnimationFrame = fn => { callback = fn; return 0; };
    globalThis.cancelAnimationFrame = () => {};
    try {
        await import('../../resources/js/erd/render-batches.mjs?adapter-test');
        const data = factory();
        data.nodes = [{ id: 1 }, { id: 2 }, { id: 3 }];
        data.$el = { dataset: { erdBatchSize: '2' }, dispatchEvent: event => events.push(event.type) };
        data.$nextTick = fn => fn();
        assert.equal(data.rendering, true);
        assert.deepEqual(data.visibleNodes, []);
        data.init(); callback();
        assert.equal(data.visibleNodes.length, 2);
        callback();
        assert.equal(data.rendering, false);
        assert.deepEqual(events, ['erd-render-complete']);
        data.nodes.push({ id: 4 });
        assert.equal(data.visibleNodes.length, 4);
        data.destroy();
    } finally {
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[key];
            else globalThis[key] = value;
        }
    }
});

test('large relational boards mount viewport shells while retaining the complete model', async () => {
    const { visibleTableNodes } = await import('../../resources/js/erd/render-batches.mjs');
    const nodes=Array.from({length:500},(_,i)=>({id:String(i),position:{x:i*500,y:0},dimensions:{width:380,height:96},data:{viewMode:'compact'}}));
    const visible=visibleTableNodes(nodes,{x:0,y:0,zoom:1},{width:1000,height:800});
    assert.ok(visible.length<10);assert.equal(nodes.length,500);
    const next=visibleTableNodes(nodes,{x:-20000,y:0,zoom:1},{width:1000,height:800});
    assert.ok(next.some(n=>n.id==='40'));assert.ok(!next.some(n=>n.id==='0'));
    assert.equal(visibleTableNodes(nodes.slice(0,100),{x:0,y:0,zoom:1},{width:1000,height:800}).length,100);
});
