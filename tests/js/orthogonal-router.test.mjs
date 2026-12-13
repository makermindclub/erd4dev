import { test } from 'node:test';
import assert from 'node:assert/strict';
import { routeOrthogonal, offsetEndpoint, segmentBlocked } from '../../resources/js/erd/orthogonal-router.mjs';

test('marker offsets follow all four handle orientations', () => {
    for (const [position, x, y] of [['left', -6, 0], ['right', 6, 0], ['top', 0, -6], ['bottom', 0, 6]]) {
        assert.deepEqual(offsetEndpoint({ x: 0, y: 0, position }, 6), { x, y, position });
    }
});

for (const sourcePosition of ['left', 'right', 'top', 'bottom']) {
    for (const targetPosition of ['left', 'right', 'top', 'bottom']) {
        test(`valid terminal segments: ${sourcePosition} → ${targetPosition}`, () => {
            const result = routeOrthogonal({ sourceX: 20, sourceY: 30, targetX: 420, targetY: 330, sourcePosition, targetPosition });
            assert.ok(!/NaN|Infinity/.test(result.path));
            const points = result.points;
            const first = offsetEndpoint({ x: 20, y: 30, position: sourcePosition }, 48);
            const last = offsetEndpoint({ x: 420, y: 330, position: targetPosition }, 48);
            assert.deepEqual(points[1], { x: first.x, y: first.y });
            assert.deepEqual(points.at(-2), { x: last.x, y: last.y });
            for (let i = 1; i < points.length; i++) assert.ok(points[i].x === points[i - 1].x || points[i].y === points[i - 1].y);
        });
    }
}

test('routes around an intervening table and separates parallel lanes', () => {
    const endpoints = { sourceX: 0, sourceY: 100, sourcePosition: 'right', targetX: 700, targetY: 100, targetPosition: 'left' };
    const obstacle = { left: 200, right: 500, top: 0, bottom: 240 };
    const a = routeOrthogonal(endpoints, [obstacle]);
    const b = routeOrthogonal(endpoints, [obstacle], 1);
    for (let i = 1; i < a.points.length; i++) assert.equal(segmentBlocked(a.points[i - 1], a.points[i], [obstacle]), false);
    assert.notEqual(a.path, b.path);
    assert.deepEqual(a, routeOrthogonal(endpoints, [obstacle]));
});

test('coincident handles and bounded fallback always produce finite paths', () => {
    const endpoints = { sourceX: 0, sourceY: 0, sourcePosition: 'right', targetX: 0, targetY: 0, targetPosition: 'right' };
    const result = routeOrthogonal(endpoints, [{ left: -100, right: 100, top: -100, bottom: 100 }]);
    assert.ok(!/NaN|Infinity/.test(result.path));
    assert.ok(result.path.startsWith('M'));
});

test('same-side stacked tables use one clean outside corridor without tiny marker-offset jogs', () => {
    const e={sourceX:380,sourceY:480,sourcePosition:'right',targetX:386,targetY:90,targetPosition:'right'};
    const result=routeOrthogonal(e);
    assert.equal((result.path.match(/ Q/g)??[]).length,2,'only the two corridor corners should be rounded');
    assert.ok(!result.path.includes('NaN'));
});
