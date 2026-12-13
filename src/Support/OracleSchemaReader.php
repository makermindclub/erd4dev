<?php

namespace Makermind\Erd4dev\Support;

use Illuminate\Database\Connection;

/** Read-only Oracle dictionary adapter. Every owner/table value is bound. */
final class OracleSchemaReader
{
    private ?string $owner = null;

    private bool $ownSchema = false;

    public function __construct(private readonly Connection $database) {}

    public function getTables(?string $schema = null): array
    {
        if ($this->owner === null) {
            $session = $this->database->selectOne("select SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') as \"owner\", USER as \"login\" from dual");
            $this->owner = $session->owner;
            $this->ownSchema = $this->owner === ($session->login ?? null);
        }
        if ($schema !== null && $schema !== $this->owner) {
            $this->ownSchema = false;
        }
        $sql = $this->ownSchema
            ? 'select table_name as "name", ? as "schema" from user_tables where nested = \'NO\' and secondary = \'N\' and (iot_type is null or iot_type = \'IOT\') order by table_name'
            : 'select table_name as "name", owner as "schema" from all_tables where owner = ? and nested = \'NO\' and secondary = \'N\' and (iot_type is null or iot_type = \'IOT\') order by table_name';
        $rows = $this->database->select($sql, [$schema ?? $this->owner]);

        return array_map(static fn ($row) => ['name' => $row->name, 'schema' => $row->schema,
            'schema_qualified_name' => $row->schema.'.'.$row->name], $rows);
    }

    public function getColumns(string $qualified): array
    {
        $sql = 'select column_name as "name", data_type as "type", char_length as "char_length",
            data_length as "data_length", data_precision as "precision", data_scale as "scale",
            nullable as "nullable", identity_column as "identity_column"
            from all_tab_columns where owner = ? and table_name = ? order by column_id';
        if ($this->ownSchema) {
            $sql = str_replace('from all_tab_columns where owner = ?', 'from user_tab_columns where ? = USER', $sql);
        }
        $rows = $this->database->select($sql, $this->reference($qualified));

        return array_map(fn ($row) => ['name' => $row->name, 'type' => $this->columnType($row),
            'custom_type' => $this->customType($row),
            'nullable' => $row->nullable === 'Y', 'auto_increment' => $row->identity_column === 'YES'], $rows);
    }

    public function getIndexes(string $qualified): array
    {
        $bindings = $this->reference($qualified);
        $constraintSql = 'select k.constraint_name as "name", c.column_name as "column_name", k.constraint_type as "kind"
            from all_constraints k join all_cons_columns c on c.owner = k.owner and c.constraint_name = k.constraint_name
            where k.owner = ? and k.table_name = ? and k.constraint_type in (\'P\', \'U\') order by k.constraint_name, c.position';
        if ($this->ownSchema) {
            $constraintSql = str_replace(['all_constraints', 'all_cons_columns', 'c.owner = k.owner and ', 'k.owner = ?'], ['user_constraints', 'user_cons_columns', '', '? = USER'], $constraintSql);
        }
        $constraints = $this->database->select($constraintSql, $bindings);
        $indexSql = 'select i.index_name as "name",
            case when e.index_name is null then c.column_name else null end as "column_name", \'U\' as "kind"
            from all_indexes i join all_ind_columns c on c.index_owner = i.owner and c.index_name = i.index_name
            left join all_ind_expressions e on e.index_owner = c.index_owner and e.index_name = c.index_name and e.column_position = c.column_position
            where i.table_owner = ? and i.table_name = ? and i.uniqueness = \'UNIQUE\'
            and not exists (select 1 from all_constraints k where k.owner = i.table_owner and k.index_name = i.index_name and k.constraint_type in (\'P\', \'U\'))
            order by i.index_name, c.column_position';
        if ($this->ownSchema) {
            $indexSql = str_replace(['all_indexes', 'all_ind_columns', 'all_ind_expressions', 'all_constraints', 'c.index_owner = i.owner and ', 'e.index_owner = c.index_owner and ', 'i.table_owner = ?', 'k.owner = i.table_owner and '], ['user_indexes', 'user_ind_columns', 'user_ind_expressions', 'user_constraints', '', '', '? = USER', ''], $indexSql);
        }
        $indexes = $this->database->select($indexSql, $bindings);
        $result = [];
        foreach ([...$constraints, ...$indexes] as $row) {
            $id = $row->kind.':'.$row->name;
            $result[$id] ??= ['name' => $row->name, 'columns' => [], 'primary' => $row->kind === 'P', 'unique' => true];
            $result[$id]['columns'][] = $row->column_name;
        }

        return array_values($result);
    }

    public function getForeignKeys(string $qualified): array
    {
        if ($this->ownSchema) {
            $rows = $this->database->select('select k.constraint_name as "name", src.column_name as "column_name",
                k.r_owner as "foreign_schema", dest.table_name as "foreign_table", dest.column_name as "foreign_column",
                k.r_constraint_name as "foreign_constraint", src.position as "position"
                from user_constraints k
                join user_cons_columns src on src.constraint_name = k.constraint_name
                left join user_cons_columns dest on dest.constraint_name = k.r_constraint_name and dest.position = src.position and k.r_owner = USER
                where ? = USER and k.table_name = ? and k.constraint_type = \'R\' order by k.constraint_name, src.position', $this->reference($qualified));
            foreach ($rows as $row) {
                if ($row->foreign_table !== null) {
                    continue;
                }
                $target = $this->database->selectOne('select table_name as "foreign_table", column_name as "foreign_column"
                    from all_cons_columns where owner = ? and constraint_name = ? and position = ?', [$row->foreign_schema, $row->foreign_constraint, $row->position]);
                $row->foreign_table = $target->foreign_table ?? $row->foreign_constraint;
                $row->foreign_column = $target->foreign_column ?? 'unavailable';
            }
        } else {
            $rows = $this->database->select('select k.constraint_name as "name", src.column_name as "column_name",
                dest.owner as "foreign_schema", dest.table_name as "foreign_table", dest.column_name as "foreign_column"
                from all_constraints k
                join all_cons_columns src on src.owner = k.owner and src.constraint_name = k.constraint_name
                join all_cons_columns dest on dest.owner = k.r_owner and dest.constraint_name = k.r_constraint_name and dest.position = src.position
                where k.owner = ? and k.table_name = ? and k.constraint_type = \'R\' order by k.constraint_name, src.position', $this->reference($qualified));
        }
        $result = [];
        foreach ($rows as $row) {
            $result[$row->name] ??= ['name' => $row->name, 'columns' => [], 'foreign_schema' => $row->foreign_schema,
                'foreign_table' => $row->foreign_table, 'foreign_columns' => []];
            $result[$row->name]['columns'][] = $row->column_name;
            $result[$row->name]['foreign_columns'][] = $row->foreign_column;
        }

        return array_values($result);
    }

    private function reference(string $qualified): array
    {
        return str_contains($qualified, '.') ? explode('.', $qualified, 2) : [$this->owner, $qualified];
    }

    private function customType(object $column): ?string
    {
        $type = strtoupper($column->type);
        if ($type === 'NUMBER' && ($column->precision === null || (int) $column->scale < 0 || (int) $column->scale > (int) $column->precision)) {
            return $column->scale === null ? 'NUMBER' : 'NUMBER('.($column->precision ?? '*').','.$column->scale.')';
        }
        if ($type === 'FLOAT') {
            return $column->precision === null ? 'FLOAT' : 'FLOAT('.$column->precision.')';
        }
        if (str_starts_with($type, 'TIMESTAMP') || str_starts_with($type, 'INTERVAL') || in_array($type, ['NCLOB', 'LONG RAW'], true)) {
            return $type;
        }

        return null;
    }

    private function columnType(object $column): string
    {
        $type = strtolower($column->type);
        if (in_array($type, ['varchar2', 'nvarchar2', 'char', 'nchar', 'raw'], true)) {
            return $type.'('.($type === 'raw' ? $column->data_length : $column->char_length).')';
        }
        if ($type === 'number' && $column->precision !== null && (int) $column->scale >= 0) {
            return 'number('.$column->precision.','.($column->scale ?? 0).')';
        }

        return $type;
    }
}
