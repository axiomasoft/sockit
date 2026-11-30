<?php

declare(strict_types=1);

use SocKit\Schema\Internal\RlsPredicateAnalyzer;

it('accepts strict tenant-isolated predicates and correlated verified parent subqueries', function (string $expr, string $table, array $columns, array $verifiedParents): void {
    /** @var list<string> $columnList */
    $columnList = array_values(array_filter($columns, is_string(...)));
    /** @var array<string, true> $verified */
    $verified = array_fill_keys(array_filter(array_keys($verifiedParents), is_string(...)), true);
    expect(RlsPredicateAnalyzer::isValid($expr, 'panel_a', $table, $columnList, $verified))->toBeTrue();
})->with([
    'direct equality' => [
        "((installation)::text = current_setting('app.tenant'::text, true))",
        'posts',
        ['id', 'installation', 'body'],
        [],
    ],
    'reversed operand order' => [
        "current_setting('app.tenant'::text, true) = (installation)::text",
        'posts',
        ['id', 'installation', 'body'],
        [],
    ],
    'nullif setting wrapper' => [
        "((installation)::text = NULLIF(current_setting('app.tenant'::text, true), ''::text))",
        'posts',
        ['id', 'installation'],
        [],
    ],
    'split_part namespace binding' => [
        "(split_part((namespace)::text, '/'::text, 1) = current_setting('app.tenant'::text, true))",
        'receipts',
        ['id', 'namespace', 'command_key'],
        [],
    ],
    'AND narrowing extra filter' => [
        "(((installation)::text = current_setting('app.tenant'::text, true)) AND (visibility = 'visible'::text))",
        'posts',
        ['id', 'installation', 'visibility'],
        [],
    ],
    'OR where both branches enforce tenant' => [
        "(((installation)::text = current_setting('app.tenant'::text, true)) OR ((source_installation)::text = current_setting('app.tenant'::text, true)))",
        'outbox',
        ['id', 'installation', 'source_installation'],
        [],
    ],
    'correlated EXISTS against verified parent' => [
        '(EXISTS (SELECT 1 FROM panel_a.posts p WHERE ((p.id)::text = (post_revisions.post_id)::text)))',
        'post_revisions',
        ['id', 'post_id'],
        ['posts' => true],
    ],
    'IN subquery against verified parent' => [
        '((post_id IN (SELECT posts.id FROM panel_a.posts)))',
        'post_revisions',
        ['id', 'post_id'],
        ['posts' => true],
    ],
]);

it('rejects permissive, tautological, negated, or unverified predicates', function (string $expr, string $table, array $columns, array $verifiedParents): void {
    /** @var list<string> $columnList */
    $columnList = array_values(array_filter($columns, is_string(...)));
    /** @var array<string, true> $verified */
    $verified = array_fill_keys(array_filter(array_keys($verifiedParents), is_string(...)), true);
    expect(RlsPredicateAnalyzer::isValid($expr, 'panel_a', $table, $columnList, $verified))->toBeFalse();
})->with([
    'true literal' => ['true', 'posts', ['id', 'installation'], []],
    '1=1 tautology' => ['(1 = 1)', 'posts', ['id', 'installation'], []],
    'non-empty setting check without column' => ["(current_setting('app.tenant'::text, true) <> ''::text)", 'receipts', ['id', 'namespace'], []],
    'inequality operator' => ["((installation)::text <> current_setting('app.tenant'::text, true))", 'posts', ['id', 'installation'], []],
    'NOT wrapper' => ["(NOT ((installation)::text = current_setting('app.tenant'::text, true)))", 'posts', ['id', 'installation'], []],
    'OR true bypass' => ["(((installation)::text = current_setting('app.tenant'::text, true)) OR true)", 'posts', ['id', 'installation'], []],
    'OR non-tenant flag' => ["(((installation)::text = current_setting('app.tenant'::text, true)) OR (is_public = true))", 'posts', ['id', 'installation', 'is_public'], []],
    'uncorrelated EXISTS' => ['(EXISTS (SELECT 1 FROM panel_a.posts p WHERE (p.id IS NOT NULL)))', 'post_revisions', ['id', 'post_id'], ['posts' => true]],
    'EXISTS against unverified parent' => ['(EXISTS (SELECT 1 FROM panel_a.posts p WHERE ((p.id)::text = (post_revisions.post_id)::text)))', 'post_revisions', ['id', 'post_id'], []],
    'coalesce fallback on column' => ["(COALESCE(installation, current_setting('app.tenant'::text, true)) = current_setting('app.tenant'::text, true))", 'posts', ['id', 'installation'], []],
    'column equal itself' => ['((installation)::text = (installation)::text)', 'posts', ['id', 'installation'], []],
]);
