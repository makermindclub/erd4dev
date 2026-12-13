"""Print a disposable MySQL 8.0 fixture; never connects to a database.

Creates two databases with 191 tables each. The selected database has 2876
columns, 537 indexes, 79 FKs and three targets the editor cannot represent.
Run this SQL only on an isolated test server: database names are fixed.
"""

specs = [
    ('integracoes_ifood', 'empresa_id', None),
    ('ifood_merchant', 'empresa_id', 'integracoes_ifood(empresa_id)'),
    ('entregadors_conquistas', 'conquista_id', 'conquistas(id)'),
    ('entregadors_stickers', 'sticker_id', 'stickers(id)'),
    ('parents', None, None),
    ('children', 'parent_id', 'parents(id)'),
] + [(f'table_{i}', 'parent_id', 'parents(id)' if i <= 75 else None) for i in range(1, 186)]

print('CREATE DATABASE bee_entregame;\nCREATE DATABASE beetesting;')
print('USE bee_entregame;\nSET FOREIGN_KEY_CHECKS=0;')
for index, (name, column, target) in enumerate(specs):
    definitions = ['id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY']
    if column:
        definitions.append(f'{column} BIGINT UNSIGNED NULL')
    payloads = 15 - len(definitions) + (11 if name == 'table_185' else 0)
    definitions.extend(f'payload_{i} VARCHAR(32) NULL' for i in range(1, payloads + 1))
    definitions.append('INDEX lookup_idx(payload_1)')
    if index < 75:
        definitions.append('INDEX lookup2_idx(payload_2)')
    if name == 'integracoes_ifood':
        definitions.append('INDEX empresa_idx(empresa_id)')
    if target:
        definitions.append(f'FOREIGN KEY ({column}) REFERENCES {target}')
    print(f'CREATE TABLE {name} (' + ', '.join(definitions) + ');')
for name, _, _ in specs:
    print(f'CREATE TABLE beetesting.{name} LIKE bee_entregame.{name};')
print("INSERT INTO parents(payload_1) VALUES ('private-row-canary');")
print('SET FOREIGN_KEY_CHECKS=1;')
