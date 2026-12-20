<?php

declare(strict_types=1);

namespace SocKit\Schema\Internal;

use Packman\Attributes\Internal;
use PDO;

/** Required catalog invariants, independent of rollback's deliberately exact fingerprint. */
#[Internal]
final class ReadinessCatalog
{
    /** @param array<string, mixed> $physical
     * @return list<array{code:string, entity:string, component:mixed, step:string, path:string, action:string}> */
    public function inspect(PDO $pdo, array $physical, string $digest, string $rlsMode = 'disabled', ?string $rlsRole = null): array
    {
        $problems = [];
        $schema = SchemaValues::text(SchemaValues::map($physical['location'])['schema']);
        $effectiveRole = null;
        if ($rlsMode === 'enforced') {
            $effectiveRole = $this->resolveEnforcedRole($pdo, $rlsRole);
            if ($effectiveRole === null) {
                $problems[] = [
                    'code' => 'SCHEMA_RLS_ROLE_INVALID',
                    'entity' => 'storage',
                    'component' => 'sockit.kernel',
                    'step' => 'catalog',
                    'path' => 'sockit.storage.rls_role',
                    'action' => 'Configure a non-superuser role without BYPASSRLS so enforced PostgreSQL row-level security cannot be bypassed at runtime.',
                ];
            }
        }
        // PostgreSQL 18+ also represents NOT NULL in pg_constraint, including NOT VALID rows.
        $namedNotNull = (int) SchemaValues::text($pdo->getAttribute(PDO::ATTR_SERVER_VERSION)) >= 18;
        $enforced = $namedNotNull ? 'c.conenforced' : 'true';
        $pendingRls = [];
        foreach (SchemaValues::map($physical['entities']) as $entity => $value) {
            $spec = SchemaValues::map($value);
            $tableName = SchemaValues::text($spec['table']);
            $table = SnapshotDdl::qualified(schema: $schema, table: $tableName);
            $add = static function (string $code, string $path) use (&$problems, $entity, $spec): void {
                $problems[] = ['code' => $code, 'entity' => $entity, 'component' => $spec['owner'], 'step' => 'catalog', 'path' => $path,
                    'action' => 'Restore the required frozen table/column/index/constraint and ownership from the consumer migration. Preserve host data; doctor performs no repairs.'];
            };
            $rows = $this->rows($pdo, "SELECT c.oid::text AS oid, c.relkind, c.relpersistence, c.relrowsecurity, c.relforcerowsecurity, c.relispartition, obj_description(c.oid, 'pg_class') AS receipt,
                (SELECT count(*) FROM pg_trigger t WHERE t.tgrelid=c.oid AND NOT t.tgisinternal) AS triggers,
                (SELECT count(*) FROM pg_rewrite r WHERE r.ev_class=c.oid) AS rules FROM pg_class c WHERE c.oid=to_regclass(?)", [$table]);
            if ($rows === []) {
                $add('SCHEMA_TABLE_MISSING', $table);

                continue;
            }
            $row = $rows[0];
            $baseIncompatible = $row['relkind'] !== 'r' || $row['relpersistence'] !== 'p' || $row['relispartition'] !== false || $row['triggers'] !== 0 || $row['rules'] !== 0;
            $rlsEligible = false;
            if ($rlsMode === 'enforced') {
                if ($baseIncompatible || $row['relrowsecurity'] !== true || $row['relforcerowsecurity'] !== true) {
                    $add('SCHEMA_TABLE_INCOMPATIBLE', $table);
                } elseif ($effectiveRole !== null) {
                    $rlsEligible = true;
                }
            } elseif ($baseIncompatible || $row['relrowsecurity'] !== false || $row['relforcerowsecurity'] !== false) {
                $add('SCHEMA_TABLE_INCOMPATIBLE', $table);
            }
            $receipt = $row['receipt'];
            if (! is_string($receipt) || preg_match('/^sockit\.snapshot\.v1:'.preg_quote($digest, '/').':'.preg_quote(SchemaValues::text($row['oid']), '/').':[a-f0-9]{32}$/D', $receipt) !== 1) {
                $add('SCHEMA_OWNERSHIP_CHANGED', $table);
            }
            $columns = [];
            foreach ($this->rows($pdo, 'SELECT a.attname, format_type(a.atttypid,a.atttypmod) AS type, a.attnotnull, a.attidentity, a.attgenerated, co.collname AS collation, pg_get_expr(d.adbin,d.adrelid) AS default_expr FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum LEFT JOIN pg_collation co ON co.oid=a.attcollation WHERE a.attrelid=to_regclass(?) AND a.attnum>0 AND NOT a.attisdropped', [$table]) as $column) {
                $columns[SchemaValues::text($column['attname'])] = $column;
            }
            if ($rlsEligible) {
                $pendingRls[$tableName] = [
                    'entity' => $entity,
                    'spec' => $spec,
                    'tableName' => $tableName,
                    'table' => $table,
                    'columns' => array_keys($columns),
                ];
            }
            $required = SchemaValues::map($spec['columns']);
            $model = SchemaValues::map($spec['model']);
            $primary = SchemaValues::map($spec['primary']);
            $mandatory = [];
            foreach ($required as $name => $definition) {
                $definition = SchemaValues::map($definition);
                if ($namedNotNull && $definition['nullable'] === false) {
                    $mandatory[$name] = true;
                }
                $column = $columns[$name] ?? null;
                if ($column === null) {
                    $add('SCHEMA_COLUMN_MISSING', $table.'.'.$name);

                    continue;
                }
                $length = $definition['length'];
                assert(is_int($length) || $length === null);
                $type = match ($definition['type']) {
                    'string' => 'character varying('.(string) $length.')',
                    'json' => 'jsonb', 'timestamp' => 'timestamp(6) with time zone', default => $definition['type'],
                };
                $identity = $model['incrementing'] === true && $primary['columns'] === [$name];
                $defaultValue = $definition['default'];
                assert(is_string($defaultValue) || is_int($defaultValue) || is_bool($defaultValue) || $defaultValue === null);
                $default = $definition['hasDefault'] === true ? SnapshotDdl::literal($defaultValue) : null;
                if ($column['type'] !== $type || $column['attnotnull'] !== ! $definition['nullable'] || $column['attidentity'] !== ($identity ? 'd' : '') || $column['attgenerated'] !== ''
                    || ($definition['collation'] !== null && $column['collation'] !== $definition['collation'])
                    || $this->expression($column['default_expr']) !== $this->expression($default)) {
                    $add('SCHEMA_COLUMN_INCOMPATIBLE', $table.'.'.$name);
                }
            }
            foreach (array_diff_key($columns, $required) as $name => $column) {
                if ($column['attnotnull'] === true && $column['default_expr'] === null && $column['attidentity'] === '' && $column['attgenerated'] === '') {
                    $add('SCHEMA_HOST_COLUMN_REQUIRES_VALUE', $table.'.'.$name);
                }
            }
            $expected = [SchemaValues::text($primary['name']) => 'PRIMARY KEY ('.SnapshotDdl::columns($primary['columns']).')'];
            foreach (SchemaValues::map($spec['checks']) as $check) {
                $check = SchemaValues::map($check);
                $expected[SchemaValues::text($check['name'])] = 'CHECK ('.$this->check(check: $check, columns: $required).')';
            }
            foreach (SchemaValues::map($spec['foreign_keys']) as $key) {
                $key = SchemaValues::map($key);
                $delete = match ($key['on_delete']) {
                    'cascade' => ' ON DELETE CASCADE', 'set_null' => ' ON DELETE SET NULL', default => ' ON DELETE RESTRICT'
                };
                $expected[SchemaValues::text($key['name'])] = 'FOREIGN KEY ('.SnapshotDdl::columns($key['columns']).') REFERENCES '.SnapshotDdl::qualified(schema: SchemaValues::text($key['schema']), table: SchemaValues::text($key['table'])).'('.SnapshotDdl::columns($key['references']).')'.$delete;
            }
            $actual = [];
            $constraints = "SELECT c.conname, c.contype, c.convalidated, c.condeferrable, c.condeferred, {$enforced} AS enforced,
                pg_get_constraintdef(c.oid) AS definition, a.attname AS required_column
                FROM pg_constraint c LEFT JOIN pg_attribute a ON c.contype='n' AND a.attrelid=c.conrelid
                AND c.conkey=ARRAY[a.attnum] AND a.attnum>0 AND NOT a.attisdropped
                WHERE c.conrelid=to_regclass(?)";
            foreach ($this->rows($pdo, $constraints, [$table]) as $constraint) {
                $name = SchemaValues::text($constraint['conname']);
                $valid = $constraint['convalidated'] === true && $constraint['enforced'] === true
                    && $constraint['condeferrable'] === false && $constraint['condeferred'] === false;
                if ($constraint['contype'] === 'n') {
                    // Names are host-selected. Match exactly one live attribute of this table.
                    $column = $constraint['required_column'];
                    if (! $valid || ! is_string($column) || ! isset($mandatory[$column]) || ($columns[$column]['attnotnull'] ?? null) !== true) {
                        $add('SCHEMA_CONSTRAINT_INCOMPATIBLE', $table.'.'.$name);
                    } else {
                        unset($mandatory[$column]);
                    }

                    continue;
                }
                $actual[$name] = true;
                if (! isset($expected[$name]) || ! $valid || $this->expression($constraint['definition']) !== $this->expression($expected[$name])) {
                    $add('SCHEMA_CONSTRAINT_INCOMPATIBLE', $table.'.'.$name);
                }
            }
            foreach ($mandatory as $column => $_) {
                $add('SCHEMA_CONSTRAINT_MISSING', $table.'.'.$column.' NOT NULL');
            }
            foreach (array_diff_key($expected, $actual) as $name => $_) {
                $add('SCHEMA_CONSTRAINT_MISSING', $table.'.'.$name);
            }
            $indexes = [];
            foreach ($this->rows($pdo, 'SELECT c.relname, i.indisunique, i.indisvalid, i.indisready, i.indimmediate, pg_get_indexdef(i.indexrelid) AS definition FROM pg_index i JOIN pg_class c ON c.oid=i.indexrelid WHERE i.indrelid=to_regclass(?)', [$table]) as $index) {
                $indexes[SchemaValues::text($index['relname'])] = $index;
            }
            $knownIndexes = [SchemaValues::text($primary['name'])];
            foreach (SchemaValues::map($spec['indexes']) as $value) {
                $knownIndexes[] = SchemaValues::text(SchemaValues::map($value)['name']);
            }
            foreach ($indexes as $name => $index) {
                if ($index['indisunique'] === true && ! in_array($name, $knownIndexes, true)) {
                    $add('SCHEMA_UNEXPECTED_UNIQUE_INDEX', $table.'.'.$name);
                }
            }
            foreach ([['name' => $primary['name'], 'columns' => $primary['columns'], 'unique' => true], ...array_values(SchemaValues::map($spec['indexes']))] as $value) {
                $index = SchemaValues::map($value);
                $name = SchemaValues::text($index['name']);
                $actualIndex = $indexes[$name] ?? null;
                $definition = 'CREATE '.($index['unique'] === true ? 'UNIQUE ' : '').'INDEX '.$name.' ON '.$table.' USING btree ('.SnapshotDdl::columns($index['columns']).')';
                if ($actualIndex === null || $actualIndex['indisvalid'] !== true || $actualIndex['indisready'] !== true || $actualIndex['indimmediate'] !== true || $this->expression($actualIndex['definition']) !== $this->expression($definition)) {
                    $add('SCHEMA_INDEX_INCOMPATIBLE', $table.'.'.$name);
                }
            }
        }

        if ($rlsMode === 'enforced' && $effectiveRole !== null) {
            $this->verifyPendingRls(pdo: $pdo, schema: $schema, effectiveRole: $effectiveRole, pendingRls: $pendingRls, problems: $problems);
        }

        return $problems;
    }

    private function resolveEnforcedRole(PDO $pdo, ?string $rlsRole): ?string
    {
        $rows = $rlsRole === null
            ? $this->rows($pdo, 'SELECT rolname, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user', [])
            : $this->rows($pdo, 'SELECT rolname, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = ?', [$rlsRole]);
        if ($rows === [] || $rows[0]['rolsuper'] !== false || $rows[0]['rolbypassrls'] !== false) {
            return null;
        }

        return SchemaValues::text($rows[0]['rolname']);
    }

    /**
     * @param  array<string, array{entity: string, spec: array<string, mixed>, tableName: string, table: string, columns: list<string>}>  $pendingRls
     * @param  list<array{code:string, entity:string, component:mixed, step:string, path:string, action:string}>  $problems
     */
    private function verifyPendingRls(PDO $pdo, string $schema, string $effectiveRole, array $pendingRls, array &$problems): void
    {
        if ($pendingRls === []) {
            return;
        }

        $policiesByTable = [];
        foreach ($pendingRls as $tableName => $entry) {
            $sql = "SELECT policyname, permissive, cmd, qual, with_check,
                ('public' = ANY(roles) OR EXISTS (
                         SELECT 1 FROM unnest(roles) AS r(role_name)
                         WHERE r.role_name <> 'public'
                           AND EXISTS (SELECT 1 FROM pg_roles pr WHERE pr.rolname = r.role_name)
                           AND pg_has_role(CAST(? AS name), r.role_name, 'USAGE')
                )) AS applies_to_role
                FROM pg_policies WHERE schemaname = ? AND tablename = ?";
            $policiesByTable[$tableName] = array_values(array_filter(
                $this->rows($pdo, $sql, [$effectiveRole, $schema, $tableName]),
                static fn (array $policy): bool => $policy['applies_to_role'] === true
                    && strtoupper(SchemaValues::text($policy['permissive'])) === 'PERMISSIVE',
            ));
        }

        $verified = [];
        $failures = [];
        do {
            $progressed = false;
            foreach ($pendingRls as $tableName => $entry) {
                if (isset($verified[$tableName])) {
                    continue;
                }
                $status = $this->evaluateTablePolicies(
                    schema: $schema,
                    tableName: $tableName,
                    columns: $entry['columns'],
                    policies: $policiesByTable[$tableName],
                    verifiedParents: $this->verifiedParentKeys($schema, $entry['spec'], $verified),
                );
                if ($status === 'verified') {
                    $verified[$tableName] = true;
                    unset($failures[$tableName]);
                    $progressed = true;
                } else {
                    $failures[$tableName] = $status;
                }
            }
        } while ($progressed);

        foreach ($pendingRls as $tableName => $entry) {
            if (isset($verified[$tableName])) {
                continue;
            }
            $problems[] = [
                'code' => $failures[$tableName] ?? 'SCHEMA_RLS_POLICY_MISSING',
                'entity' => $entry['entity'],
                'component' => $entry['spec']['owner'],
                'step' => 'catalog',
                'path' => $entry['table'],
                'action' => 'Restore valid tenant-isolated PostgreSQL policies across SELECT, INSERT, UPDATE, and DELETE for the runtime role.',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, true>  $verified
     * @return array<string, list<array<string, string>>>
     */
    private function verifiedParentKeys(string $schema, array $spec, array $verified): array
    {
        $parents = [];
        foreach (SchemaValues::map($spec['foreign_keys']) as $value) {
            $key = SchemaValues::map($value);
            $parent = SchemaValues::text($key['table']);
            if ($key['schema'] !== $schema || ! isset($verified[$parent])) {
                continue;
            }
            $columns = $key['columns'];
            $references = $key['references'];
            if (is_array($columns) && is_array($references) && $columns !== [] && count($columns) === count($references)) {
                $parents[$parent][] = array_combine(array_map(SchemaValues::text(...), $columns), array_map(SchemaValues::text(...), $references));
            }
        }

        return $parents;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $policies
     * @param  array<string, list<array<string, string>>>  $verifiedParents
     */
    private function evaluateTablePolicies(
        string $schema,
        string $tableName,
        array $columns,
        array $policies,
        array $verifiedParents,
    ): string {
        if ($policies === []) {
            return 'SCHEMA_RLS_POLICY_MISSING';
        }

        $covered = ['SELECT' => false, 'INSERT' => false, 'UPDATE' => false, 'DELETE' => false];
        $hasInvalidPolicy = false;

        foreach ($policies as $policy) {
            $cmd = strtoupper(SchemaValues::text($policy['cmd']));
            $qual = $policy['qual'];
            $withCheck = $policy['with_check'];

            $qualValid = is_string($qual) && RlsPredicateAnalyzer::isValid($qual, $schema, $tableName, $columns, $verifiedParents);
            $insertCheckValid = is_string($withCheck) && RlsPredicateAnalyzer::isValid($withCheck, $schema, $tableName, $columns, $verifiedParents);
            $checkOk = $withCheck === null || $insertCheckValid;

            $policyValid = match ($cmd) {
                'ALL', 'UPDATE' => $qualValid && $checkOk,
                'SELECT', 'DELETE' => $qualValid,
                'INSERT' => $insertCheckValid,
                default => false,
            };

            if (! $policyValid) {
                $hasInvalidPolicy = true;

                continue;
            }

            if ($cmd === 'ALL') {
                $covered = ['SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => true];
            } elseif (array_key_exists($cmd, $covered)) {
                $covered[$cmd] = true;
            }
        }

        if ($hasInvalidPolicy) {
            return 'SCHEMA_RLS_POLICY_INVALID';
        }

        return in_array(false, $covered, true) ? 'SCHEMA_RLS_POLICY_MISSING' : 'verified';
    }

    /** @return array<string, mixed> */
    public function deliveries(PDO $pdo, string $table, string $panel): array
    {
        $result = [];
        foreach ($this->rows($pdo, 'SELECT deliveries FROM '.$table.' WHERE panel=?', [$panel]) as $row) {
            $states = SchemaValues::map(json_decode(SchemaValues::text($row['deliveries']), true, flags: JSON_THROW_ON_ERROR));
            foreach ($states as $consumer => $value) {
                $state = SchemaValues::map($value);
                $status = SchemaValues::text($state['status'] ?? null);
                $reason = $state['reason'] ?? $state['quarantine_reason'] ?? null;
                $key = $consumer.':'.$status;
                $previous = $result[$key] ?? ['consumer' => $consumer, 'status' => $status, 'count' => 0, 'reasons' => []];
                $previous['count']++;
                if (is_string($reason) && ! in_array($reason, $previous['reasons'], true)) {
                    $previous['reasons'][] = $reason;
                }
                $result[$key] = $previous;
            }
        }

        return $result;
    }

    /** pg_get_constraintdef's canonical shape for the finite declarative check vocabulary.
     * @param array<string, mixed> $check
     * @param array<string, mixed> $columns */
    private function check(array $check, array $columns): string
    {
        $names = $check['columns'];
        $values = $check['values'];
        assert(is_array($names) && is_array($values));
        $column = SnapshotDdl::identifier(SchemaValues::text($names[0]));
        $type = SchemaValues::map($columns[SchemaValues::text($names[0])])['type'];
        $text = in_array($type, ['string', 'uuid', 'bigint', 'integer'], true) ? '('.$column.')' : $column;
        $other = '';
        if ($check['kind'] === 'nonnull_iff') {
            $other = SnapshotDdl::identifier(SchemaValues::text($names[1]));
            if (SchemaValues::map($columns[SchemaValues::text($names[1])])['type'] === 'string') {
                $other = '('.$other.')';
            }
        }
        $literal = static fn (mixed $value): string => SnapshotDdl::literal(SchemaValues::text($value));
        $list = 'ARRAY['.implode(',', array_map($literal, $values)).']';

        return match ($check['kind']) {
            'one_of' => '('.$text.' = ANY ('.($type === 'string' ? '('.$list.')' : $list).'))',
            'byte_length' => '((octet_length('.$text.') >= 1) AND (octet_length('.$text.') <= '.SchemaValues::text($values[0]).'))',
            'nonnull_iff' => '(('.$column.' IS NOT NULL) = (NOT ('.$other.' IS DISTINCT FROM '.$literal($values[0]).')))',
            'matches' => '('.$text.' ~ '.$literal($values[0]).')',
            'json_object' => '(jsonb_typeof('.$column.") = 'object')",
            'positive' => '('.$column.' >= 1)',
            default => throw new \LogicException('Unsupported declarative check'),
        };
    }

    /** Normalize only deparser decoration; literals remain exact, including spaces/parentheses. */
    private function expression(mixed $expression): string
    {
        if ($expression === null) {
            return '';
        }
        $sql = SchemaValues::text($expression);
        preg_match_all('/(?:E)?\'(?:\'\'|\\\\.|[^\'])*\'|"[^"]*"|[a-zA-Z_][a-zA-Z_0-9]*|[0-9]+|[^\s]/', $sql, $matches);
        $tokens = [];
        $raw = $matches[0];
        foreach ($raw as $i => $token) {
            $token = $raw[$i];
            // Only deparser casts on the known column types; retain grouping and literals.
            if ($token === ':' && ($raw[$i + 1] ?? null) === ':' && in_array($raw[$i + 2] ?? null, ['text', 'character'], true)) {
                $raw[$i] = $raw[$i + 1] = $raw[$i + 2] = '';
                $end = $i + 3;
                if (($raw[$end] ?? null) === 'varying') {
                    $raw[$end++] = '';
                }
                if (($raw[$end] ?? null) === '[' && ($raw[$end + 1] ?? null) === ']') {
                    $raw[$end] = $raw[$end + 1] = '';
                }

                continue;
            }
            if ($token === '') {
                continue;
            }
            if (str_starts_with($token, "E'")) {
                $token = substr($token, 1);
            } elseif (str_starts_with($token, '"')) {
                $token = substr($token, 1, -1);
            } elseif (! str_starts_with($token, "'")) {
                $token = strtolower($token);
            }
            $tokens[] = $token;
        }

        return implode(' ', $tokens);
    }

    /** @param list<string> $bindings
     * @return list<array<string, mixed>> */
    private function rows(PDO $pdo, string $sql, array $bindings): array
    {
        $query = $pdo->prepare($sql);
        $query->execute($bindings);

        return array_values(array_map(SchemaValues::map(...), $query->fetchAll(PDO::FETCH_ASSOC)));
    }
}
