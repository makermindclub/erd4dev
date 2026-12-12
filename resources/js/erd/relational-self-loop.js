import { roundedPath } from './orthogonal-router.mjs';
const outwardVector = (position) => ({
    top: { x: 0, y: -1 },
    right: { x: 1, y: 0 },
    bottom: { x: 0, y: 1 },
    left: { x: -1, y: 0 },
}[position] ?? { x: 0, y: 0 });

const midpoint = (from, to) => ({
    x: (from.x + to.x) / 2,
    y: (from.y + to.y) / 2,
});

/**
 * Routes a recursive FK around the outside of its table using the supplied
 * endpoint coordinates, without storing absolute waypoints.
 */
export function relationalSelfLoopPath({
    sourceX,
    sourceY,
    sourcePosition,
    targetX,
    targetY,
    targetPosition,
    loopGap = 54,
}) {
    const source = { x: sourceX, y: sourceY };
    const target = { x: targetX, y: targetY };
    const sourceVector = outwardVector(sourcePosition);
    const targetVector = outwardVector(targetPosition);
    const sourceOutside = {
        x: source.x + sourceVector.x * loopGap,
        y: source.y + sourceVector.y * loopGap,
    };
    const targetOutside = {
        x: target.x + targetVector.x * loopGap,
        y: target.y + targetVector.y * loopGap,
    };
    const sameSide = sourcePosition === targetPosition;
    const corner = sourceVector.x !== 0
        ? { x: sourceOutside.x, y: targetOutside.y }
        : { x: targetOutside.x, y: sourceOutside.y };
    const outerPoints = sameSide
        ? [sourceOutside, targetOutside]
        : [sourceOutside, corner, targetOutside];

    const labelPosition = sameSide
        ? midpoint(sourceOutside, targetOutside)
        : (() => {
            const firstOuterLength = Math.hypot(
                corner.x - sourceOutside.x,
                corner.y - sourceOutside.y,
            );
            const secondOuterLength = Math.hypot(
                targetOutside.x - corner.x,
                targetOutside.y - corner.y,
            );

            return firstOuterLength >= secondOuterLength
                ? midpoint(sourceOutside, corner)
                : midpoint(corner, targetOutside);
        })();

    return {
        points: [source, ...outerPoints, target],
        path: roundedPath([source, ...outerPoints, target], 12),
        labelPosition,
        labelOffsetX: Math.abs(target.x - source.x) / 2,
        labelOffsetY: Math.abs(target.y - source.y) / 2,
    };
}
