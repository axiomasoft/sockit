<?php

declare(strict_types=1);

use SocKit\Schema\Internal\RlsPredicateAnalyzer;

it('accepts strict tenant-isolated predicates and correlated verified parent subqueries', function (string $expr, string $table, array $columns, array $verifiedParents): void {
    /** @var list<string> $columns */
    /** @var array<string, list<array<string, string>>> $verifiedParents */
    expect(RlsPredicateAnalyzer::isValid($expr, 'panel_a', $table, $columns, $verifiedParents))->toBeTrue();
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
    'typed company identifier' => [
        "company_id = current_setting('host.company_id'::text, true)::uuid",
        'posts',
        ['company_id'],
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
        ['posts' => [['post_id' => 'id']]],
    ],
    'IN subquery against verified parent' => [
        '((post_id IN (SELECT posts.id FROM panel_a.posts)))',
        'post_revisions',
        ['id', 'post_id'],
        ['posts' => [['post_id' => 'id']]],
    ],
    'correlated EXISTS against a composite parent key' => [
        '(EXISTS (SELECT 1 FROM panel_a.posts p WHERE p.id = post_revisions.post_id AND p.panel = post_revisions.panel))',
        'post_revisions',
        ['post_id', 'panel'],
        ['posts' => [['post_id' => 'id', 'panel' => 'panel']]],
    ],
]);

it('rejects permissive, tautological, negated, or unverified predicates', function (string $expr, string $table, array $columns, array $verifiedParents): void {
    /** @var list<string> $columns */
    /** @var array<string, list<array<string, string>>> $verifiedParents */
    expect(RlsPredicateAnalyzer::isValid($expr, 'panel_a', $table, $columns, $verifiedParents))->toBeFalse();
})->with([
    'true literal' => ['true', 'posts', ['id', 'installation'], []],
    '1=1 tautology' => ['(1 = 1)', 'posts', ['id', 'installation'], []],
    'non-empty setting check without column' => ["(current_setting('app.tenant'::text, true) <> ''::text)", 'receipts', ['id', 'namespace'], []],
    'inequality operator' => ["((installation)::text <> current_setting('app.tenant'::text, true))", 'posts', ['id', 'installation'], []],
    'NOT wrapper' => ["(NOT ((installation)::text = current_setting('app.tenant'::text, true)))", 'posts', ['id', 'installation'], []],
    'OR true bypass' => ["(((installation)::text = current_setting('app.tenant'::text, true)) OR true)", 'posts', ['id', 'installation'], []],
    'OR non-tenant flag' => ["(((installation)::text = current_setting('app.tenant'::text, true)) OR (is_public = true))", 'posts', ['id', 'installation', 'is_public'], []],
    'non-tenant column' => ["visibility = current_setting('app.tenant', true)", 'posts', ['installation', 'visibility'], []],
    'non-tenant setting' => ["installation = current_setting('app.visibility', true)", 'posts', ['installation'], []],
    'tenant key in an unrelated expression' => ["left(installation, 1) = current_setting('app.tenant', true)", 'posts', ['installation'], []],
    'setting in an unrelated expression' => ["installation = left(current_setting('app.tenant', true), 1)", 'posts', ['installation'], []],
    'wrong namespace segment' => ["split_part(namespace, '/', 2) = current_setting('app.tenant', true)", 'receipts', ['namespace'], []],
    'uncorrelated EXISTS' => ['(EXISTS (SELECT 1 FROM panel_a.posts p WHERE (p.id IS NOT NULL)))', 'post_revisions', ['id', 'post_id'], ['posts' => [['post_id' => 'id']]]],
    'separate parent and child references' => ['EXISTS (SELECT 1 FROM panel_a.posts p WHERE p.id IS NOT NULL AND post_revisions.post_id = post_revisions.post_id)', 'post_revisions', ['post_id'], ['posts' => [['post_id' => 'id']]]],
    'correlation bypassed by OR' => ['EXISTS (SELECT 1 FROM panel_a.posts p WHERE p.id = post_revisions.post_id OR true)', 'post_revisions', ['post_id'], ['posts' => [['post_id' => 'id']]]],
    'aggregate creates a row without a matching parent' => ['EXISTS (SELECT count(*) FROM panel_a.posts p WHERE p.id = post_revisions.post_id)', 'post_revisions', ['post_id'], ['posts' => [['post_id' => 'id']]]],
    'partial composite foreign key' => ['EXISTS (SELECT 1 FROM panel_a.posts p WHERE p.id = post_revisions.post_id)', 'post_revisions', ['post_id', 'panel'], ['posts' => [['post_id' => 'id', 'panel' => 'panel']]]],
    'unrelated IN projection' => ['post_id IN (SELECT posts.audit_id FROM panel_a.posts)', 'post_revisions', ['post_id'], ['posts' => [['post_id' => 'id']]]],
    'EXISTS against unverified parent' => ['(EXISTS (SELECT 1 FROM panel_a.posts p WHERE ((p.id)::text = (post_revisions.post_id)::text)))', 'post_revisions', ['id', 'post_id'], []],
    'coalesce fallback on column' => ["(COALESCE(installation, current_setting('app.tenant'::text, true)) = current_setting('app.tenant'::text, true))", 'posts', ['id', 'installation'], []],
    'column equal itself' => ['((installation)::text = (installation)::text)', 'posts', ['id', 'installation'], []],
]);
