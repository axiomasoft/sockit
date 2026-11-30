<?php

declare(strict_types=1);

namespace SocKit\Schema\Internal;

use Packman\Attributes\Internal;

/** Strictly verifies PostgreSQL row-level security predicates enforce tenant isolation via session context or a verified parent table. */
#[Internal]
final class RlsPredicateAnalyzer
{
    private const array KEYWORDS = [
        'and', 'or', 'not', 'is', 'null', 'true', 'false', 'in', 'exists', 'select', 'from', 'where',
        'like', 'ilike', 'similar', 'distinct', 'coalesce', 'nullif', 'case', 'when', 'then', 'else', 'end',
        'any', 'all', 'some', 'union', 'intersect', 'except', 'join', 'on', 'as', 'between',
    ];

    /**
     * @param  list<string>  $tableColumns
     * @param  array<string, true>  $verifiedTables
     */
    public static function isValid(
        string $expression,
        string $schema,
        string $tableName,
        array $tableColumns,
        array $verifiedTables = [],
    ): bool {
        $tokens = self::tokenize(trim($expression));
        if ($tokens === []) {
            return false;
        }

        $pos = 0;
        $valid = self::parseOr($tokens, $pos, $schema, $tableName, $tableColumns, $verifiedTables);

        return $valid && $pos === count($tokens);
    }

    /** @return list<array{type: string, value: string, lower: string}> */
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
                $tokens[] = ['type' => 'IDENT', 'value' => $ident, 'lower' => strtolower($ident)];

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

    /**
     * @param  list<array{type: string, value: string, lower: string}>  $tokens
     * @param  list<string>  $tableColumns
     * @param  array<string, true>  $verifiedTables
     */
    private static function parseOr(
        array $tokens,
        int &$pos,
        string $schema,
        string $tableName,
        array $tableColumns,
        array $verifiedTables,
    ): bool {
        $valid = self::parseAnd($tokens, $pos, $schema, $tableName, $tableColumns, $verifiedTables);

        while (self::matchWord($tokens, $pos, 'or')) {
            $right = self::parseAnd($tokens, $pos, $schema, $tableName, $tableColumns, $verifiedTables);
            $valid = $valid && $right;
        }

        return $valid;
    }

    /**
     * @param  list<array{type: string, value: string, lower: string}>  $tokens
     * @param  list<string>  $tableColumns
     * @param  array<string, true>  $verifiedTables
     */
    private static function parseAnd(
        array $tokens,
        int &$pos,
        string $schema,
        string $tableName,
        array $tableColumns,
        array $verifiedTables,
    ): bool {
        $valid = self::parseNot($tokens, $pos, $schema, $tableName, $tableColumns, $verifiedTables);

        while (self::matchWord($tokens, $pos, 'and')) {
            $right = self::parseNot($tokens, $pos, $schema, $tableName, $tableColumns, $verifiedTables);
            $valid = $valid || $right;
        }

        return $valid;
    }

    /**
     * @param  list<array{type: string, value: string, lower: string}>  $tokens
     * @param  list<string>  $tableColumns
     * @param  array<string, true>  $verifiedTables
     */
    private static function parseNot(
        array $tokens,
        int &$pos,
        string $schema,
        string $tableName,
        array $tableColumns,
        array $verifiedTables,
    ): bool {
        if (self::matchWord($tokens, $pos, 'not')) {
            self::parseNot($tokens, $pos, $schema, $tableName, $tableColumns, $verifiedTables);

            return false;
        }

        return self::parsePrimary($tokens, $pos, $schema, $tableName, $tableColumns, $verifiedTables);
    }

    /**
     * @param  list<array{type: string, value: string, lower: string}>  $tokens
     * @param  list<string>  $tableColumns
     * @param  array<string, true>  $verifiedTables
     */
    private static function parsePrimary(
        array $tokens,
        int &$pos,
        string $schema,
        string $tableName,
        array $tableColumns,
        array $verifiedTables,
    ): bool {
        $count = count($tokens);
        if ($pos >= $count) {
            return false;
        }

        if ($tokens[$pos]['value'] === '(') {
            $close = self::matchingParen($tokens, $pos);
            if ($close === null) {
                $pos = $count;

                return false;
            }

            $next = $tokens[$close + 1] ?? null;
            $endsBooleanGroup = $next === null
                || $next['value'] === ')'
                || ($next['type'] === 'IDENT' && in_array($next['lower'], ['and', 'or'], true));

            if ($endsBooleanGroup) {
                $inner = array_slice($tokens, $pos + 1, $close - $pos - 1);
                $pos = $close + 1;
                if ($inner === []) {
                    return false;
                }
                $innerPos = 0;

                return self::parseOr($inner, $innerPos, $schema, $tableName, $tableColumns, $verifiedTables)
                    && $innerPos === count($inner);
            }
        }

        // Consume one atomic comparison/predicate until top-level AND, OR, or closing ')' of an outer group.
        $start = $pos;
        $depth = 0;
        while ($pos < $count) {
            $tok = $tokens[$pos];
            if ($tok['value'] === '(') {
                $depth++;
                $pos++;

                continue;
            }
            if ($tok['value'] === ')') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
                $pos++;

                continue;
            }
            if ($depth === 0 && $tok['type'] === 'IDENT' && in_array($tok['lower'], ['and', 'or'], true)) {
                break;
            }
            $pos++;
        }

        $atom = array_slice($tokens, $start, $pos - $start);

        return self::isValidAtom($atom, $schema, $tableName, $tableColumns, $verifiedTables);
    }

    /**
     * @param  list<array{type: string, value: string, lower: string}>  $atom
     * @param  list<string>  $tableColumns
     * @param  array<string, true>  $verifiedTables
     */
    private static function isValidAtom(
        array $atom,
        string $schema,
        string $tableName,
        array $tableColumns,
        array $verifiedTables,
    ): bool {
        if ($atom === []) {
            return false;
        }

        if ($atom[0]['type'] === 'IDENT' && $atom[0]['lower'] === 'exists' && ($atom[1]['value'] ?? null) === '(') {
            $close = self::matchingParen($atom, 1);
            if ($close === null || $close !== count($atom) - 1) {
                return false;
            }

            return self::isValidExistsSubquery(array_slice($atom, 2, $close - 2), $schema, $tableName, $tableColumns, $verifiedTables);
        }

        // Reject negative, inequality, or pattern comparisons at depth 0.
        $depth = 0;
        $eqIndex = null;
        $inSubqueryIndex = null;
        $atomCount = count($atom);
        for ($i = 0; $i < $atomCount; $i++) {
            $tok = $atom[$i];
            if ($tok['value'] === '(') {
                $depth++;

                continue;
            }
            if ($tok['value'] === ')') {
                $depth--;

                continue;
            }
            if ($depth !== 0) {
                continue;
            }
            if ($tok['type'] === 'OP' && in_array($tok['value'], ['<>', '!=', '<', '>', '<=', '>=', '~'], true)) {
                return false;
            }
            if ($tok['type'] === 'IDENT' && in_array($tok['lower'], ['is', 'like', 'ilike', 'similar', 'not', 'distinct'], true)) {
                return false;
            }
            if ($tok['type'] === 'IDENT' && $tok['lower'] === 'in' && ($atom[$i + 1]['value'] ?? null) === '(' && ($atom[$i + 2]['lower'] ?? null) === 'select') {
                if ($inSubqueryIndex !== null || $eqIndex !== null) {
                    return false;
                }
                $inSubqueryIndex = $i;
            }
            if ($tok['value'] === '=') {
                if ($eqIndex !== null || $inSubqueryIndex !== null) {
                    return false;
                }
                $eqIndex = $i;
            }
        }

        if ($inSubqueryIndex !== null) {
            $lhs = array_slice($atom, 0, $inSubqueryIndex);
            $close = self::matchingParen($atom, $inSubqueryIndex + 1);
            if ($close === null || $close !== $atomCount - 1) {
                return false;
            }
            $subquery = array_slice($atom, $inSubqueryIndex + 2, $close - ($inSubqueryIndex + 2));

            return self::referencesTableColumn($lhs, $tableName, $tableColumns)
                && self::subqueryReferencesVerifiedParent($subquery, $schema, $verifiedTables) !== null;
        }

        if ($eqIndex === null || $eqIndex === 0 || $eqIndex >= $atomCount - 1) {
            return false;
        }

        $left = array_slice($atom, 0, $eqIndex);
        $right = array_slice($atom, $eqIndex + 1);

        $leftHasSetting = self::containsCurrentSetting($left);
        $rightHasSetting = self::containsCurrentSetting($right);
        if ($leftHasSetting === $rightHasSetting) {
            return false;
        }

        $columnSide = $leftHasSetting ? $right : $left;
        $settingSide = $leftHasSetting ? $left : $right;

        return self::isValidSettingSide($settingSide)
            && ! self::containsConditionalFallback($columnSide)
            && self::referencesTableColumn($columnSide, $tableName, $tableColumns);
    }

    /** @param list<array{type: string, value: string, lower: string}> $tokens */
    private static function containsCurrentSetting(array $tokens): bool
    {
        $count = count($tokens);
        for ($i = 0; $i < $count - 1; $i++) {
            if ($tokens[$i]['type'] === 'IDENT' && $tokens[$i]['lower'] === 'current_setting' && $tokens[$i + 1]['value'] === '(') {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{type: string, value: string, lower: string}> $tokens */
    private static function containsConditionalFallback(array $tokens): bool
    {
        foreach ($tokens as $tok) {
            if ($tok['type'] === 'IDENT' && in_array($tok['lower'], ['coalesce', 'nullif', 'case'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{type: string, value: string, lower: string}> $tokens */
    private static function isValidSettingSide(array $tokens): bool
    {
        // Expect current_setting(...) with only casts, string concatenation, or harmless scalar normalizers.
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if ($tok['type'] === 'IDENT' && in_array($tok['lower'], ['coalesce', 'case', 'select', 'or', 'and'], true)) {
                return false;
            }
        }

        return self::containsCurrentSetting($tokens);
    }

    /**
     * @param  list<array{type: string, value: string, lower: string}>  $tokens
     * @param  list<string>  $tableColumns
     */
    private static function referencesTableColumn(array $tokens, string $tableName, array $tableColumns): bool
    {
        $lowerColumns = array_map(strtolower(...), $tableColumns);
        $lowerTable = strtolower($tableName);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if ($tok['type'] !== 'IDENT') {
                continue;
            }

            // Skip ::type casts (e.g. ::text, ::character varying)
            $prev = $tokens[$i - 1] ?? null;
            if ($prev !== null && $prev['value'] === '::') {
                continue;
            }
            if ($i >= 2 && $tokens[$i - 2]['value'] === '::' && $tokens[$i - 1]['lower'] === 'character' && $tok['lower'] === 'varying') {
                continue;
            }

            // Skip function calls like split_part(...)
            $next = $tokens[$i + 1] ?? null;
            if ($next !== null && $next['value'] === '(') {
                continue;
            }

            // If followed by '.', it is a table/schema qualifier, not a column name.
            if ($next !== null && $next['value'] === '.') {
                continue;
            }

            // If preceded by '.', verify the qualifier is this table name (not an external alias/table).
            if ($prev !== null && $prev['value'] === '.') {
                $qualifier = $tokens[$i - 2] ?? null;
                if ($qualifier !== null && $qualifier['type'] === 'IDENT' && $qualifier['lower'] === $lowerTable
                    && in_array($tok['lower'], $lowerColumns, true)) {
                    return true;
                }

                continue;
            }

            if (! in_array($tok['lower'], self::KEYWORDS, true) && in_array($tok['lower'], $lowerColumns, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{type: string, value: string, lower: string}>  $subquery
     * @param  array<string, true>  $verifiedTables
     * @return array{table: string, alias: string, where: list<array{type: string, value: string, lower: string}>}|null
     */
    private static function subqueryReferencesVerifiedParent(array $subquery, string $schema, array $verifiedTables): ?array
    {
        if (($subquery[0]['lower'] ?? null) !== 'select') {
            return null;
        }
        $count = count($subquery);
        $depth = 0;
        $fromPos = null;
        $wherePos = null;

        for ($i = 0; $i < $count; $i++) {
            $tok = $subquery[$i];
            if ($tok['value'] === '(') {
                $depth++;

                continue;
            }
            if ($tok['value'] === ')') {
                $depth--;

                continue;
            }
            if ($depth !== 0) {
                continue;
            }
            if ($tok['type'] === 'IDENT' && in_array($tok['lower'], ['union', 'intersect', 'except', 'join'], true)) {
                return null;
            }
            if ($tok['type'] === 'IDENT' && $tok['lower'] === 'from' && $fromPos === null) {
                $fromPos = $i;
            } elseif ($tok['type'] === 'IDENT' && $tok['lower'] === 'where' && $wherePos === null) {
                $wherePos = $i;
            }
        }

        if ($fromPos === null || $fromPos + 1 >= $count) {
            return null;
        }

        $cursor = $fromPos + 1;
        $first = $subquery[$cursor];
        if ($first['type'] !== 'IDENT') {
            return null;
        }

        $parentTable = $first['lower'];
        $cursor++;
        if (($subquery[$cursor]['value'] ?? null) === '.') {
            if ($first['lower'] !== strtolower($schema)) {
                return null;
            }
            $cursor++;
            $second = $subquery[$cursor] ?? null;
            if ($second === null || $second['type'] !== 'IDENT') {
                return null;
            }
            $parentTable = $second['lower'];
            $cursor++;
        }

        $lowerVerified = array_change_key_case($verifiedTables, CASE_LOWER);
        if (! isset($lowerVerified[$parentTable])) {
            return null;
        }

        $alias = $parentTable;
        if (isset($subquery[$cursor]) && $subquery[$cursor]['type'] === 'IDENT' && $subquery[$cursor]['lower'] === 'as') {
            $cursor++;
        }
        if (isset($subquery[$cursor]) && $subquery[$cursor]['type'] === 'IDENT'
            && ! in_array($subquery[$cursor]['lower'], ['where', 'group', 'order', 'limit'], true)) {
            $alias = $subquery[$cursor]['lower'];
            $cursor++;
        }

        if ($cursor < ($wherePos ?? $count)) {
            // Multiple FROM tables (comma join) rejected.
            return null;
        }

        $where = $wherePos === null ? [] : array_slice($subquery, $wherePos + 1);

        return ['table' => $parentTable, 'alias' => $alias, 'where' => $where];
    }

    /**
     * @param  list<array{type: string, value: string, lower: string}>  $subquery
     * @param  list<string>  $tableColumns
     * @param  array<string, true>  $verifiedTables
     */
    private static function isValidExistsSubquery(
        array $subquery,
        string $schema,
        string $tableName,
        array $tableColumns,
        array $verifiedTables,
    ): bool {
        $info = self::subqueryReferencesVerifiedParent($subquery, $schema, $verifiedTables);
        if ($info === null || $info['where'] === []) {
            return false;
        }

        // Must correlate at least one child column to the verified parent table alias with equality.
        $where = $info['where'];
        $hasEq = false;
        $hasParentCol = false;
        foreach ($where as $idx => $tok) {
            if ($tok['value'] === '=') {
                $hasEq = true;
            }
            if ($tok['type'] === 'IDENT' && $tok['lower'] === $info['alias'] && ($where[$idx + 1]['value'] ?? null) === '.') {
                $hasParentCol = true;
            }
        }

        return $hasEq && $hasParentCol && self::referencesTableColumn($where, $tableName, $tableColumns);
    }

    /** @param list<array{type: string, value: string, lower: string}> $tokens */
    private static function matchWord(array $tokens, int &$pos, string $word): bool
    {
        if (isset($tokens[$pos]) && $tokens[$pos]['type'] === 'IDENT' && $tokens[$pos]['lower'] === $word) {
            $pos++;

            return true;
        }

        return false;
    }

    /** @param list<array{type: string, value: string, lower: string}> $tokens */
    private static function matchingParen(array $tokens, int $openIndex): ?int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $openIndex; $i < $count; $i++) {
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
