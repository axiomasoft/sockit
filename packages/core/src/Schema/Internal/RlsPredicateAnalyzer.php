<?php

declare(strict_types=1);

namespace SocKit\Schema\Internal;

use Packman\Attributes\Internal;

/**
 * Strictly verifies PostgreSQL row-level security predicates enforce tenant isolation via session context or a verified parent table.
 *
 * @phpstan-type SqlToken array{type: string, value: string, lower: string}
 */
#[Internal]
final class RlsPredicateAnalyzer
{
    /**
     * @param  list<string>  $tableColumns
     * @param  array<string, list<array<string, string>>>  $verifiedParents  Verified parent tables and their child-to-parent foreign key mappings
     */
    public static function isValid(
        string $expression,
        string $schema,
        string $tableName,
        array $tableColumns,
        array $verifiedParents = [],
    ): bool {
        $tokens = self::tokenize($expression);
        // These constructs give AND/OR a different meaning than at the predicate level.
        foreach ($tokens as $token) {
            if ($token['type'] === 'IDENT' && in_array($token['lower'], ['between', 'case'], true)) {
                return false;
            }
        }
        $tenantColumns = array_filter($tableColumns, static fn (string $column): bool => preg_match('/^(?:(?:tenant|company|installation)(?:_id)?|source_installation)$/D', $column) === 1);
        $hasNamespace = in_array('namespace', $tableColumns, true);

        return self::proves($tokens, static function (array $atom) use ($schema, $tableName, $tenantColumns, $hasNamespace, $verifiedParents): bool {
            $equality = self::splitAt($atom, '=');
            if ($equality !== null) {
                [$left, $right] = $equality;

                return (self::isTenantSetting($right) && self::isTenantKey($left, $schema, $tableName, $tenantColumns, $hasNamespace))
                    || (self::isTenantSetting($left) && self::isTenantKey($right, $schema, $tableName, $tenantColumns, $hasNamespace));
            }

            // Child records with their own tenant key must enforce that key.
            return $tenantColumns === [] && ! $hasNamespace && self::isParentCheck($atom, $schema, $tableName, $verifiedParents);
        });
    }

    /** @return list<SqlToken> */
    private static function tokenize(string $sql): array
    {
        $len = strlen($sql);
        $i = 0;
        $tokens = [];

        while ($i < $len) {
            $ch = $sql[$i];

            if (ctype_space($ch)) {
                $i++;

                continue;
            }

            if ($ch === "'") {
                $start = $i++;
                while ($i < $len) {
                    if ($sql[$i] === "'" && ($i + 1 < $len && $sql[$i + 1] === "'")) {
                        $i += 2;

                        continue;
                    }
                    if ($sql[$i] === "'") {
                        $i++;

                        break;
                    }
                    $i++;
                }
                $val = substr($sql, $start, $i - $start);
                $tokens[] = ['type' => 'STRING', 'value' => $val, 'lower' => strtolower($val)];

                continue;
            }

            if ($ch === '"') {
                $i++;
                $ident = '';
                while ($i < $len) {
                    if ($sql[$i] === '"' && ($i + 1 < $len && $sql[$i + 1] === '"')) {
                        $ident .= '"';
                        $i += 2;

                        continue;
                    }
                    if ($sql[$i] === '"') {
                        $i++;

                        break;
                    }
                    $ident .= $sql[$i];
                    $i++;
                }
                $tokens[] = ['type' => 'QUOTED', 'value' => $ident, 'lower' => $ident];

                continue;
            }

            $two = substr($sql, $i, 2);
            if (in_array($two, ['<>', '!=', '<=', '>=', '::', '||'], true)) {
                $tokens[] = ['type' => 'OP', 'value' => $two, 'lower' => $two];
                $i += 2;

                continue;
            }

            if (str_contains('(),.=<>+-*/[]~', $ch)) {
                $type = str_contains('(),.', $ch) ? 'PUNCT' : 'OP';
                $tokens[] = ['type' => $type, 'value' => $ch, 'lower' => $ch];
                $i++;

                continue;
            }

            if (ctype_digit($ch)) {
                $start = $i;
                while ($i < $len && (ctype_digit($sql[$i]) || $sql[$i] === '.')) {
                    $i++;
                }
                $val = substr($sql, $start, $i - $start);
                $tokens[] = ['type' => 'NUMBER', 'value' => $val, 'lower' => $val];

                continue;
            }

            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i;
                while ($i < $len && (ctype_alnum($sql[$i]) || $sql[$i] === '_' || $sql[$i] === '$')) {
                    $i++;
                }
                $val = substr($sql, $start, $i - $start);
                $tokens[] = ['type' => 'IDENT', 'value' => $val, 'lower' => strtolower($val)];

                continue;
            }

            $tokens[] = ['type' => 'OTHER', 'value' => $ch, 'lower' => $ch];
            $i++;
        }

        return $tokens;
    }

    /** @param list<SqlToken> $tokens
     * @param  callable(list<SqlToken>): bool  $proof
     */
    private static function proves(array $tokens, callable $proof): bool
    {
        while (($tokens[0]['value'] ?? null) === '(' && self::matchingParen($tokens, 0) === count($tokens) - 1) {
            $tokens = array_slice($tokens, 1, -1);
        }
        $parts = self::split($tokens, 'or');
        if (count($parts) > 1) {
            foreach ($parts as $part) {
                if (! self::proves($part, $proof)) {
                    return false;
                }
            }

            return true;
        }
        $parts = self::split($tokens, 'and');
        if (count($parts) > 1) {
            foreach ($parts as $part) {
                if (self::proves($part, $proof)) {
                    return true;
                }
            }

            return false;
        }

        return $tokens !== [] && $proof($tokens);
    }

    /** @param list<SqlToken> $tokens
     * @return list<list<SqlToken>>
     */
    private static function split(array $tokens, string $delimiter): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        foreach ($tokens as $index => $token) {
            if ($depth === 0 && $token['lower'] === $delimiter && in_array($token['type'], ['IDENT', 'OP', 'PUNCT'], true)) {
                $parts[] = array_slice($tokens, $start, $index - $start);
                $start = $index + 1;
            }
            if (in_array($token['type'], ['PUNCT', 'OP'], true)) {
                $depth += match ($token['value']) {
                    '(', '[' => 1, ')', ']' => -1, default => 0,
                };
            }
        }
        $parts[] = array_slice($tokens, $start);

        return $parts;
    }

    /** @param list<SqlToken> $tokens
     * @return array{list<SqlToken>, list<SqlToken>}|null
     */
    private static function splitAt(array $tokens, string $delimiter): ?array
    {
        $parts = self::split($tokens, $delimiter);

        return count($parts) === 2 ? [$parts[0], $parts[1]] : null;
    }

    /** @param list<SqlToken> $tokens
     * @param  array<string>  $tenantColumns
     */
    private static function isTenantKey(array $tokens, string $schema, string $table, array $tenantColumns, bool $hasNamespace): bool
    {
        if (in_array(self::column($tokens, [[], [$table], [$schema, $table]]), $tenantColumns, true)) {
            return true;
        }
        $args = $hasNamespace ? self::arguments($tokens, 'split_part') : null;

        return $args !== null && count($args) === 3
            && self::column($args[0], [[], [$table], [$schema, $table]]) === 'namespace'
            && self::values(self::unwrap($args[1])) === ["'/'"]
            && self::values($args[2]) === ['1'];
    }

    /** @param list<SqlToken> $tokens */
    private static function isTenantSetting(array $tokens): bool
    {
        $tokens = self::unwrap($tokens, setting: true);
        $nullIf = self::arguments($tokens, 'nullif');
        if ($nullIf !== null && count($nullIf) === 2 && self::values(self::unwrap($nullIf[1])) === ["''"]) {
            $tokens = $nullIf[0];
        }
        $args = self::arguments($tokens, 'current_setting');
        if ($args === null || (count($args) !== 1 && (count($args) !== 2 || ! in_array(self::values($args[1]), [['true'], ['false']], true)))) {
            return false;
        }

        $name = self::unwrap($args[0]);

        return count($name) === 1 && $name[0]['type'] === 'STRING'
            && preg_match("/^'[a-z_][a-z0-9_]*(?:\\.[a-z_][a-z0-9_]*)*\\.(?:tenant|company|installation)(?:_id)?'$/iD", $name[0]['value']) === 1;
    }

    /** @param list<SqlToken> $tokens
     * @return list<list<SqlToken>>|null
     */
    private static function arguments(array $tokens, string $function): ?array
    {
        $tokens = self::unwrap($tokens);
        $open = 1;
        if (self::values(array_slice($tokens, 0, 2)) === ['pg_catalog', '.']) {
            $open = 3;
        }
        if (($tokens[$open - 1]['lower'] ?? null) !== $function || ($tokens[$open]['value'] ?? null) !== '('
            || self::matchingParen($tokens, $open) !== count($tokens) - 1) {
            return null;
        }

        return self::split(array_slice($tokens, $open + 1, -1), ',');
    }

    /** @param list<SqlToken> $tokens
     * @param  list<list<string>>  $qualifiers
     */
    private static function column(array $tokens, array $qualifiers): ?string
    {
        $tokens = self::unwrap($tokens);
        $column = array_pop($tokens);
        if ($column === null || ! in_array($column['type'], ['IDENT', 'QUOTED'], true)) {
            return null;
        }

        foreach ($qualifiers as $qualifier) {
            $prefix = [];
            foreach ($qualifier as $identifier) {
                $prefix[] = $identifier;
                $prefix[] = '.';
            }
            if (self::values($tokens) === $prefix) {
                return $column['lower'];
            }
        }

        return null;
    }

    /** @param list<SqlToken> $tokens
     * @param  array<string, list<array<string, string>>>  $verifiedParents
     */
    private static function isParentCheck(array $tokens, string $schema, string $child, array $verifiedParents): bool
    {
        $exists = ($tokens[0]['type'] ?? null) === 'IDENT' && $tokens[0]['lower'] === 'exists';
        $in = $exists ? null : self::splitAt($tokens, 'in');
        $query = $exists ? array_slice($tokens, 1) : ($in[1] ?? []);
        if (($query[0]['value'] ?? null) !== '(' || self::matchingParen($query, 0) !== count($query) - 1
            || ($query[1]['type'] ?? null) !== 'IDENT' || $query[1]['lower'] !== 'select') {
            return false;
        }
        $select = array_slice($query, 2, -1);
        foreach (['group', 'having', 'window', 'order', 'limit', 'offset', 'fetch', 'for', 'union', 'intersect', 'except'] as $clause) {
            if (count(self::split($select, $clause)) > 1) {
                return false;
            }
        }
        $from = self::splitAt($select, 'from');
        if ($from === null) {
            return false;
        }
        [$projection, $relation] = $from;
        [$relation, $where] = self::splitAt($relation, 'where') ?? [$relation, []];
        // Readiness deparses policies with search_path set to pg_catalog.
        [$namespace, $dot, $parent, $alias, $extra] = array_pad(self::values($relation), 5, null);
        if ($alias === 'as') {
            $alias = $extra;
            $extra = $relation[5]['lower'] ?? null;
        }
        if ($namespace !== $schema || $dot !== '.' || $parent === null || $extra !== null || count($relation) > 5 || ! isset($verifiedParents[$parent])) {
            return false;
        }
        $alias ??= $parent;
        if (! SchemaValues::identifier($alias) || $alias === $child) {
            return false;
        }
        $parentQualifiers = $alias === $parent ? [[$alias], [$schema, $parent]] : [[$alias]];
        $childQualifiers = [[$child], [$schema, $child]];
        if ($in !== null) {
            $outer = self::column($in[0], [[], ...$childQualifiers]);
            $inner = self::column($projection, [[], ...$parentQualifiers]);
            foreach ($verifiedParents[$parent] as $key) {
                if (count($key) === 1 && $outer !== null && $inner !== null && ($key[$outer] ?? null) === $inner) {
                    return true;
                }
            }

            return false;
        }

        if (! in_array(self::values($projection), [['1'], ['*']], true) && self::column($projection, [[], ...$parentQualifiers]) === null) {
            return false;
        }
        foreach ($verifiedParents[$parent] as $key) {
            if ($key === []) {
                continue;
            }
            foreach ($key as $childKey => $parentKey) {
                if (! self::proves($where, static function (array $atom) use ($childQualifiers, $parentQualifiers, $childKey, $parentKey): bool {
                    $equality = self::splitAt($atom, '=');
                    if ($equality === null) {
                        return false;
                    }
                    [$left, $right] = $equality;

                    return (self::column($left, $childQualifiers) === $childKey && self::column($right, $parentQualifiers) === $parentKey)
                        || (self::column($right, $childQualifiers) === $childKey && self::column($left, $parentQualifiers) === $parentKey);
                })) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /** @param list<SqlToken> $tokens
     * @return list<SqlToken>
     */
    private static function unwrap(array $tokens, bool $setting = false): array
    {
        while ($tokens !== []) {
            if ($tokens[0]['value'] === '(' && self::matchingParen($tokens, 0) === count($tokens) - 1) {
                $tokens = array_slice($tokens, 1, -1);

                continue;
            }
            $cast = self::splitAt($tokens, '::');
            if ($cast === null) {
                break;
            }
            $type = self::values($cast[1]);
            if (! in_array($type, [['text'], ['varchar'], ['character', 'varying']], true)
                && ! ($setting && in_array($type, [['uuid'], ['smallint'], ['integer'], ['bigint']], true))) {
                break;
            }
            $tokens = $cast[0];
        }

        return $tokens;
    }

    /** @param list<SqlToken> $tokens
     * @return list<string>
     */
    private static function values(array $tokens): array
    {
        return array_column($tokens, 'lower');
    }

    /** @param list<SqlToken> $tokens */
    private static function matchingParen(array $tokens, int $openIndex): ?int
    {
        $depth = 0;
        for ($i = $openIndex, $count = count($tokens); $i < $count; $i++) {
            if ($tokens[$i]['type'] !== 'PUNCT') {
                continue;
            }
            if ($tokens[$i]['value'] === '(') {
                $depth++;
            } elseif ($tokens[$i]['value'] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }
}
