// Model-space pixels; keep arrowheads and rounded corners clear of table borders.
export const TERMINAL_CLEARANCE = 48;
export const NORMALS = { left: [-1, 0], right: [1, 0], top: [0, -1], bottom: [0, 1] };
export function offsetEndpoint(point, amount) {
    const [x, y] = NORMALS[point.position] ?? [0, 0];
    return { ...point, x: point.x + x * amount, y: point.y + y * amount };
}
export function segmentBlocked(a, b, obstacles) {
    return obstacles.some(r => a.x === b.x
        ? a.x > r.left && a.x < r.right && Math.max(a.y, b.y) > r.top && Math.min(a.y, b.y) < r.bottom
        : a.y === b.y && a.y > r.top && a.y < r.bottom && Math.max(a.x, b.x) > r.left && Math.min(a.x, b.x) < r.right);
}
const distance = (a, b) => Math.abs(a.x - b.x) + Math.abs(a.y - b.y);
const same = (a, b) => a.x === b.x && a.y === b.y;
function simplify(points) {
    const clean = points.filter((p, i) => !i || !same(p, points[i - 1]));
    return clean.filter((p, i) => !i || i === clean.length - 1
        || !((clean[i - 1].x === p.x && p.x === clean[i + 1].x) || (clean[i - 1].y === p.y && p.y === clean[i + 1].y)));
}
export function roundedPath(points, radius = 12) {
    const clean = simplify(points);
    let path = `M${clean[0].x},${clean[0].y}`;
    for (let i = 1; i < clean.length - 1; i++) {
        const a = clean[i - 1], b = clean[i], c = clean[i + 1];
        const d1 = distance(a, b), d2 = distance(b, c);
        const r = Math.min(radius, d1 / 2, d2 / 2);
        path += ` L${b.x + (a.x - b.x) / d1 * r},${b.y + (a.y - b.y) / d1 * r}`;
        path += ` Q${b.x},${b.y} ${b.x + (c.x - b.x) / d2 * r},${b.y + (c.y - b.y) / d2 * r}`;
    }
    return path + ` L${clean.at(-1).x},${clean.at(-1).y}`;
}
// A binary heap keeps A* bounded even in dense boards.
class Queue {
    values = [];
    push(item) {
        let i = this.values.length; this.values.push(item);
        while (i) { const p = (i - 1) >> 1; if (this.values[p].f <= item.f) break; this.values[i] = this.values[p]; i = p; }
        this.values[i] = item;
    }
    pop() {
        const first = this.values[0], last = this.values.pop();
        if (this.values.length) {
            let i = 0;
            while (i * 2 + 1 < this.values.length) {
                let c = i * 2 + 1;
                if (c + 1 < this.values.length && this.values[c + 1].f < this.values[c].f) c++;
                if (this.values[c].f >= last.f) break;
                this.values[i] = this.values[c]; i = c;
            }
            this.values[i] = last;
        }
        return first;
    }
}
function search(start, end, obstacles, lane) {
    // Coordinates come from obstacle borders; no canvas-sized pixel grid.
    const margin = 18 + lane * 12;
    const nearby = [...obstacles].sort((a, b) => distance(start, { x: (a.left + a.right) / 2, y: (a.top + a.bottom) / 2 })
        - distance(start, { x: (b.left + b.right) / 2, y: (b.top + b.bottom) / 2 })).slice(0, 32);
    const xs = new Set([start.x, end.x]), ys = new Set([start.y, end.y]);
    for (const r of nearby) { xs.add(r.left - margin); xs.add(r.right + margin); ys.add(r.top - margin); ys.add(r.bottom + margin); }
    if (obstacles.length) {
        xs.add(Math.min(...obstacles.map(r => r.left)) - margin); xs.add(Math.max(...obstacles.map(r => r.right)) + margin);
        ys.add(Math.min(...obstacles.map(r => r.top)) - margin); ys.add(Math.max(...obstacles.map(r => r.bottom)) + margin);
    }
    const xx = [...xs].sort((a, b) => a - b), yy = [...ys].sort((a, b) => a - b);
    const queue = new Queue(), costs = new Map(), parents = new Map();
    const initial = { ix: xx.indexOf(start.x), iy: yy.indexOf(start.y), dir: '', g: 0, f: distance(start, end) };
    const key = s => `${s.ix}:${s.iy}:${s.dir}`;
    queue.push(initial); costs.set(key(initial), 0);
    let visits = 0;
    while (queue.values.length && visits++ < 2500) {
        const current = queue.pop(), point = { x: xx[current.ix], y: yy[current.iy] };
        if (current.g !== costs.get(key(current))) continue;
        if (same(point, end)) {
            const result = [end]; let cursor = key(current);
            while (parents.has(cursor)) { const p = parents.get(cursor); result.push({ x: xx[p.ix], y: yy[p.iy] }); cursor = key(p); }
            return simplify(result.reverse());
        }
        for (const [dx, dy, dir] of [[1, 0, 'x'], [-1, 0, 'x'], [0, 1, 'y'], [0, -1, 'y']]) {
            const ix = current.ix + dx, iy = current.iy + dy;
            if (ix < 0 || iy < 0 || ix >= xx.length || iy >= yy.length) continue;
            const next = { x: xx[ix], y: yy[iy] };
            if (segmentBlocked(point, next, obstacles)) continue;
            const g = current.g + distance(point, next) + (current.dir && current.dir !== dir ? 36 : 0);
            const state = { ix, iy, dir, g, f: g + distance(next, end) };
            if (g >= (costs.get(key(state)) ?? Infinity)) continue;
            costs.set(key(state), g); parents.set(key(state), current); queue.push(state);
        }
    }
    return null;
}
export function routeOrthogonal(e, obstacles = [], lane = 0) {
    const source = { x: e.sourceX, y: e.sourceY }, target = { x: e.targetX, y: e.targetY };
    const from = offsetEndpoint({ ...source, position: e.sourcePosition }, TERMINAL_CLEARANCE + lane * 12);
    const to = offsetEndpoint({ ...target, position: e.targetPosition }, TERMINAL_CLEARANCE + lane * 12);
    const start = { x: from.x, y: from.y }, end = { x: to.x, y: to.y };
    const middleX = (start.x + end.x) / 2 + lane * 14;
    const middleY = (start.y + end.y) / 2 + lane * 14;
    const candidates = [
        [start, { x: middleX, y: start.y }, { x: middleX, y: end.y }, end],
        [start, { x: start.x, y: middleY }, { x: end.x, y: middleY }, end],
        [start, { x: end.x, y: start.y }, end], [start, { x: start.x, y: end.y }, end],
    ];
    if (e.sourcePosition === e.targetPosition) {
        if (['left', 'right'].includes(e.sourcePosition)) {
            const x = e.sourcePosition === 'left' ? Math.min(start.x, end.x) - lane * 16 : Math.max(start.x, end.x) + lane * 16;
            candidates.unshift([start, { x, y: start.y }, { x, y: end.y }, end]);
        } else {
            const y = e.sourcePosition === 'top' ? Math.min(start.y, end.y) - lane * 16 : Math.max(start.y, end.y) + lane * 16;
            candidates.unshift([start, { x: start.x, y }, { x: end.x, y }, end]);
        }
    }
    // Prevent the first/last corridor from immediately reversing into a table.
    const valid = points => {
        const p = simplify(points);
        const [sx, sy] = NORMALS[e.sourcePosition] ?? [0, 0], [tx, ty] = NORMALS[e.targetPosition] ?? [0, 0];
        return p.length < 2 || ((p[1].x - start.x) * sx + (p[1].y - start.y) * sy >= 0
            && (p.at(-2).x - end.x) * tx + (p.at(-2).y - end.y) * ty >= 0);
    };
    let middle = candidates.filter(valid).find(p => p.every((point, i) => !i || !segmentBlocked(p[i - 1], point, obstacles)));
    let fallback = false;
    const inside = p => obstacles.some(r => p.x > r.left && p.x < r.right && p.y > r.top && p.y < r.bottom);
    if (!middle && !inside(start) && !inside(end)) middle = search(start, end, obstacles, lane);
    if (!middle) { middle = candidates.find(valid) ?? candidates[0]; fallback = true; }
    // Keep explicit stubs in the contract; roundedPath never divides by zero.
    const points = [source, start, ...simplify(middle).slice(1, -1), end, target];
    let longest = 0, labelPosition = start;
    for (let i = 1; i < points.length; i++) {
        const length = distance(points[i - 1], points[i]);
        if (length > longest) { longest = length; labelPosition = { x: (points[i - 1].x + points[i].x) / 2, y: (points[i - 1].y + points[i].y) / 2 }; }
    }
    return { path: roundedPath(points), points, labelPosition, fallback };
}
