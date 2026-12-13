<?php
namespace Makermind\Erd4dev\Support;

use InvalidArgumentException;

/** A visual subset of a complete, server-side schema snapshot. */
final class RelationalCanvas
{
    public static function project(array $data, ?array $selected): array
    {
        $tables = $data['tables'] ?? [];
        $keys = $data['foreignKeys'] ?? [];
        $byId = array_column($tables, null, 'id');
        $visible = array_fill_keys($selected ?? array_keys($byId), true);
        $boundary = [];
        foreach ($keys as $key) {
            $a = $key['fromTable']; $b = $key['toTable'];
            if (!isset($byId[$a], $byId[$b]) || isset($visible[$a]) === isset($visible[$b])) continue;
            [$shown, $waiting] = isset($visible[$a]) ? [$a, $b] : [$b, $a];
            $boundary[$shown][$waiting] ??= ['id' => $waiting, 'name' => $byId[$waiting]['name'], 'relationships' => 0];
            $boundary[$shown][$waiting]['relationships']++;
        }
        foreach ($boundary as &$items) {
            uasort($items, fn ($a, $b) => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);
            $items = array_values($items);
        }
        unset($items);
        return [
            'tables' => array_values(array_filter($tables, fn ($t) => isset($visible[$t['id']]))),
            'foreignKeys' => array_values(array_filter($keys, fn ($k) => isset($visible[$k['fromTable']], $visible[$k['toTable']]))),
            'boundary' => $boundary,
            'catalog' => array_map(fn ($t) => ['id' => $t['id'], 'name' => $t['name'], 'columns' => count($t['columns'] ?? [])], $tables),
        ];
    }

    public static function validateIds(array $tables, array $ids): array
    {
        $known = array_column($tables, 'id');
        if ($ids === [] || count($ids) > count($known) || array_filter($ids, fn ($id) => !is_string($id) || !in_array($id, $known, true))) {
            throw new InvalidArgumentException('Choose at least one table from this model.');
        }
        return array_values(array_unique($ids));
    }

    public static function initialSelection(array $data, array $names, string $groupName = ''): array
    {
        $byName = array_column($data['tables'] ?? [], 'id', 'name');
        $ids = [];
        foreach ($names as $name) {
            if (!is_string($name) || !isset($byName[$name])) throw new InvalidArgumentException('Choose tables from the selected database. Refresh the table list if the database changed.');
            $ids[] = $byName[$name];
        }
        $ids = self::validateIds($data['tables'] ?? [], $ids);
        $data['visualization']['canvas']['tableIds'] = $ids;
        if (trim($groupName) !== '') $data['visualization']['canvas']['groups'] = [['id' => 'initial', 'name' => trim($groupName), 'tableIds' => $ids]];
        return $data;
    }

    /** Find space for one new node, preserving every existing position. */
    public static function revealPosition(array $table, array $source, array $shown, callable $dimensions, ?array $point = null): array
    {
        if ($point !== null && (!is_numeric($point['x'] ?? null) || !is_numeric($point['y'] ?? null)
            || !is_finite((float) $point['x']) || !is_finite((float) $point['y']))) throw new InvalidArgumentException('Choose a valid canvas position.');
        $size = $dimensions($table);
        $preferred = $point ?? ['x' => $source['x'] + $dimensions($source)['width'] + 160, 'y' => $source['y']];
        $x = max(-10000, min(10000, (float) $preferred['x'])); $y = max(-10000, min(10000, (float) $preferred['y']));
        for ($ring = 0; $ring <= count($shown) + 1; $ring++) {
            $candidates = $ring === 0 ? [[0, 0]] : [[$ring, 0], [0, $ring], [-$ring, 0], [0, -$ring], [$ring, $ring], [-$ring, $ring]];
            foreach ($candidates as [$dx, $dy]) {
                $p = ['x' => (int) round($x + $dx * ($size['width'] + 160)), 'y' => (int) round($y + $dy * ($size['height'] + 100))];
                $free = true;
                foreach ($shown as $other) {
                    $s = $dimensions($other);
                    if ($p['x'] < $other['x'] + $s['width'] + 40 && $p['x'] + $size['width'] + 40 > $other['x']
                        && $p['y'] < $other['y'] + $s['height'] + 40 && $p['y'] + $size['height'] + 40 > $other['y']) { $free = false; break; }
                }
                if ($free) return $p;
            }
        }
        return ['x' => (int) $x, 'y' => (int) ($y + (count($shown) + 2) * ($size['height'] + 100))];
    }
}
