<?php
namespace Makermind\Erd4dev\Support;

/** Presentation preferences never enter table/column/FK records or SQL export. */
final class RelationalViewState
{
    public const MODES = ['compact', 'keys', 'full'];

    public static function normalize(array $value): array
    {
        return [
            'defaultMode' => in_array($value['defaultMode'] ?? '', self::MODES, true) ? $value['defaultMode'] : 'compact',
            'overrides' => array_filter($value['overrides'] ?? [], fn ($mode) => in_array($mode, self::MODES, true)),
            'groupParallelRelationships' => (bool) ($value['groupParallelRelationships'] ?? false),
            'showColumnNamesOnEdges' => (bool) ($value['showColumnNamesOnEdges'] ?? false),
            'semanticZoom' => (bool) ($value['semanticZoom'] ?? false),
        ];
    }

    public static function mode(array $state, string $id): string
    {
        return $state['overrides'][$id] ?? $state['defaultMode'] ?? 'compact';
    }
}
