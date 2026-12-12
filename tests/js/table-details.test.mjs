import { test } from 'node:test';
import assert from 'node:assert/strict';
import { observeTableDetails } from '../../resources/js/erd/table-details.mjs';

test('large canvases share one observer and only hydrate visible table controls', async () => {
    const previous = { document: globalThis.document, IntersectionObserver: globalThis.IntersectionObserver };
    const observers = [];
    const listeners = new Map();
    const root = { addEventListener: (name, fn) => listeners.set(name, fn), removeEventListener: name => listeners.delete(name) };
    globalThis.document = { activeElement: null };
    globalThis.IntersectionObserver = class {
        constructor(fn, options) { this.fn = fn; this.options = options; this.targets = new Set(); observers.push(this); }
        observe(el) { this.targets.add(el); }
        unobserve(el) { this.targets.delete(el); }
        disconnect() { this.targets.clear(); }
    };
    try {
        const flow = { viewport: { zoom: 1 }, _draggingNodeIds: new Set() };
        const records = Array.from({ length: 100 }, (_, i) => {
            const el = { dataset: { flowNodeId: String(i) }, contains: target => target === i };
            const values = [];
            return { el, values, stop: observeTableDetails(root, el, () => flow, value => values.push(value)) };
        });
        assert.equal(observers.length, 1);
        assert.equal(observers[0].targets.size, 100);
        observers[0].fn(records.map((r, i) => ({ target: r.el, isIntersecting: i < 3 })));
        assert.equal(records.filter(r => r.values.at(-1)).length, 3);
        observers[0].fn([{ target: records[0].el, isIntersecting: false }]);
        assert.equal(records[0].values.at(-1), false);
        // Keep a focused editor mounted, then release it on blur.
        globalThis.document.activeElement = 1;
        observers[0].fn([{ target: records[1].el, isIntersecting: false }]);
        assert.equal(records[1].values.at(-1), true);
        globalThis.document.activeElement = null;
        listeners.get('focusout')();
        await Promise.resolve();
        assert.equal(records[1].values.at(-1), false);
        flow._draggingNodeIds.add('2');
        observers[0].fn([{ target: records[2].el, isIntersecting: false }]);
        assert.equal(records[2].values.at(-1), true);
        flow._draggingNodeIds.clear(); listeners.get('flow-node-drag-end')();
        assert.equal(records[2].values.at(-1), false);
        observers[0].fn([{ target: records[0].el, isIntersecting: true }]);
        flow.viewport.zoom = 0.2; listeners.get('flow-viewport-change')();
        assert.equal(records[0].values.at(-1), false);
        flow.viewport.zoom = 1; listeners.get('flow-viewport-change')();
        assert.equal(records[0].values.at(-1), true);
        records.forEach(r => r.stop());
        assert.equal(observers[0].targets.size, 0);
        assert.equal(listeners.size, 0);
    } finally {
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[key]; else globalThis[key] = value;
        }
    }
});

test('browsers without intersection observers keep table editing available', () => {
    const values = [];
    const stop = observeTableDetails({}, {}, () => ({}), value => values.push(value));
    assert.deepEqual(values, [true]);
    stop();
});

test('Alpine adapter keeps small boards immediate and manages large-board details', async () => {
    const previous = Object.fromEntries(['document', 'window', 'IntersectionObserver'].map(k => [k, globalThis[k]]));
    let factory;
    let notify;
    let disconnected = false;
    const root = { addEventListener() {}, removeEventListener() {} };
    const element = { dataset: { flowNodeId: 'e1' }, contains: () => false };
    globalThis.document = { activeElement: null, addEventListener: (name, fn) => fn() };
    globalThis.window = { Alpine: { data: (name, fn) => { factory = fn; } } };
    globalThis.IntersectionObserver = class {
        constructor(fn) { notify = fn; }
        observe() {} unobserve() {}
        disconnect() { disconnected = true; }
    };
    try {
        await import('../../resources/js/erd/table-details.mjs?alpine-test');
        const small = factory(); small.$flow = { nodes: Array(10) };
        small.init(); assert.equal(small.detailsVisible, true); small.destroy();
        const large = factory();
        large.$flow = { nodes: Array(100), viewport: { zoom: 1 } };
        large.$el = { closest: selector => selector === '.flow-container' ? root : element };
        large.init(); assert.equal(large.detailsVisible, false);
        notify([{ target: element, isIntersecting: true }]); assert.equal(large.detailsVisible, true);
        notify([{ target: element, isIntersecting: false }]); assert.equal(large.detailsVisible, false);
        large.destroy(); assert.equal(disconnected, true);
    } finally {
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[key]; else globalThis[key] = value;
        }
    }
});
