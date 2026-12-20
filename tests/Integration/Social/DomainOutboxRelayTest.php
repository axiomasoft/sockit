<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use SocKit\Audience\AudienceEvaluator;
use SocKit\Audience\AudienceGate;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Contracts\AudienceResolver;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Configuration\SocKitConfig;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Groups\Data\GroupCommand;
use SocKit\Groups\Enums\JoinPolicy;
use SocKit\Groups\Groups;
use SocKit\Groups\GroupsServiceProvider;
use SocKit\Modules\Modules;
use SocKit\Operations\Contracts\MutationAuthorityFence;
use SocKit\Operations\Contracts\OutboxConsumer;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Operations\Contracts\OwnerTransactionRunner;
use SocKit\Operations\Data\CommandEnvelope;
use SocKit\Operations\Data\DeliveryResult;
use SocKit\Operations\Data\EventEnvelope;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\Data\OutboxRecord;
use SocKit\Operations\Data\ResourceContext;
use SocKit\Operations\Enums\ReplayMode;
use SocKit\Operations\Internal\Outbox\OutboxStore;
use SocKit\Operations\Internal\Storage\OwnerStorage;
use SocKit\Operations\OperationHandles;
use SocKit\Operations\OutboxRelay;
use SocKit\Panels\Data\PanelId;
use SocKit\Panels\Panel;
use SocKit\Panels\PanelDefinitions;
use SocKit\Panels\PanelProvider;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Data\PostTransition;
use SocKit\Posts\Posts;
use SocKit\Posts\PostsServiceProvider;
use SocKit\Reactions\Data\ReactionCommand;
use SocKit\Reactions\Reactions;
use SocKit\Reactions\ReactionsServiceProvider;
use SocKit\Schema\PanelSchemaCompiler;
use SocKit\Schema\SnapshotRenderer;
use SocKit\SocKitServiceProvider;
use SocKit\Support\Data\CommandKey;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Data\Revision;
use SocKit\Support\Data\WireVersion;
use SocKit\Support\Enums\ResourceKind;
use SocKit\Support\Ids;
use SocKit\Surfaces\Contracts\TargetResolver;
use SocKit\Surfaces\Data\Incarnation;
use SocKit\Surfaces\Data\TargetRef;
use SocKit\Surfaces\Surface;
use SocKit\Surfaces\SurfaceInstances;
use SocKit\Surfaces\SurfaceProvider;
use SocKit\Tests\Fixtures\Runtime\EnvelopeAuthority;
use SocKit\Tests\Fixtures\Runtime\EnvelopeAuthorityFence;
use SocKit\Tests\Fixtures\Runtime\EnvelopeTarget;
use SocKit\Tests\Fixtures\Runtime\OutboxModule;
use SocKit\Tests\Fixtures\Runtime\RuntimeDatabase;
use SocKit\Tests\Fixtures\Runtime\RuntimeScenario;
use SocKit\Tests\Fixtures\Runtime\SqlInboxConsumer;
use SocKit\Tests\Fixtures\Schema\LoadedSnapshot;
use SocKit\Tests\Fixtures\Schema\SnapshotFixture;
use SocKit\Tests\Integration\Support\PgTarget;
use SocKit\Tests\Unit\Audience\Support\Scenario;

it('relays posts.*, groups.*, and reactions.* events without quarantine and rejects forged or guard-denied cross-resource events', function (bool $bound): void {
    $delivered = [];
    $app = new Application;
    $app->instance('config', new Repository(['sockit' => [
        'events' => ['source_generation' => '1', 'lease_seconds' => 10, 'retry_seconds' => 1, 'max_attempts' => 3],
        'panels' => [new class extends PanelProvider
        {
            public function panel(Panel $panel): Panel
            {
                return $panel->id('acme.a')->hostTypes('article')->connection('owner_a')->schema('panel_a')->prefix('a_')
                    ->modules('acme.runtime', 'sockit.posts', 'sockit.groups', 'sockit.reactions');
            }
        }::class],
        'surfaces' => [new class extends SurfaceProvider
        {
            public function surface(Surface $surface): Surface
            {
                return $surface->panel(new PanelId('acme.a'))->kind('acme.runtime')->host('article')->archiveReaders()
                    ->features('posts', 'groups', 'reactions');
            }
        }::class],
        'modules' => [
            'enabled' => ['acme.runtime', 'sockit.posts', 'sockit.groups', 'sockit.reactions'],
            'settings' => [
                'sockit.posts' => ['feed_keys' => ['current' => base64_encode(str_repeat('k', 32))], 'feed_key' => 'current'],
            ],
        ],
    ]]));
    if ($bound) {
        $app->instance(OwnerTransactionRunner::class, new class implements OwnerTransactionRunner
        {
            public function read(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $read): mixed
            {
                return $connection->transaction($read);
            }

            public function transaction(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $write): mixed
            {
                return $connection->transaction($write);
            }
        });
    }
    $app->register(SocKitServiceProvider::class);
    $app->register(PostsServiceProvider::class);
    $app->register(GroupsServiceProvider::class);
    $app->register(ReactionsServiceProvider::class);
    Modules::add($app, OutboxModule::class);
    $app->boot();

    $db = new RuntimeDatabase($app);
    $previousDb = DB::getFacadeRoot();
    DB::swap($db->capsule->getDatabaseManager());
    $fake = RuntimeScenario::trust($app);
    $evaluator = $app->make(AudienceEvaluator::class);
    $app->instance(AudienceResolver::class, $evaluator);
    $app->instance(AudienceGate::class, new AudienceGate(resolver: $evaluator, surfacePolicy: $fake->surfaces));
    $connection = $db->capsule->getConnection('owner_a');
    $target = new EnvelopeTarget($connection);
    $authority = new EnvelopeAuthority($connection);
    $fence = new EnvelopeAuthorityFence($connection);
    $app->instance(TargetResolver::class, $target);
    $app->instance(ActionAuthorizer::class, $authority);
    $app->instance(MutationAuthorityFence::class, $fence);

    $recordDelivery = static function (string $eventType) use (&$delivered, $connection): void {
        expect($connection->transactionLevel())->toBe(0)->and($connection->getPdo()->inTransaction())->toBeFalse();
        $delivered[] = $eventType;
    };
    $app->bind(SqlInboxConsumer::class, static fn () => new readonly class($recordDelivery) implements OutboxConsumer
    {
        /** @param Closure(string): void $record */
        public function __construct(private Closure $record) {}

        public function consume(EventEnvelope $event, ReplayMode $mode): DeliveryResult
        {
            ($this->record)($event->eventType);

            return DeliveryResult::confirmed();
        }
    });

    try {
        $db->owner->exec('CREATE SCHEMA panel_a');
        $panel = $app->make(PanelDefinitions::class)->all()['acme.a'];
        $schema = new PanelSchemaCompiler()->compile(panel: $panel, components: $app->make(Modules::class)->schemaComponents());
        $config = Scenario::object($connection->getConfig());
        $observed = PgTarget::query($db->owner, 'SELECT host(inet_server_addr()) AS host, inet_server_port() AS port')->fetch(PDO::FETCH_ASSOC);
        $path = SnapshotFixture::file(new SnapshotRenderer()->render(schema: $schema, connection: $connection, deployment: ['cluster' => 'owned_pg', 'endpoint' => ['host' => $config['host'], 'port' => $config['port']], 'aliases' => [$observed]]));
        try {
            new LoadedSnapshot($path)->up();
        } finally {
            unlink($path);
        }

        $db->owner->exec('CREATE TABLE panel_a.driver_envelope_authority (allowed boolean NOT NULL, generation bigint NOT NULL DEFAULT 1)');
        $db->owner->exec('INSERT INTO panel_a.driver_envelope_authority (allowed) VALUES (true)');
        $db->owner->exec('CREATE TABLE panel_a.driver_envelope_targets (id text PRIMARY KEY, incarnation bigint NOT NULL, generation text NOT NULL, privacy bigint NOT NULL, visible boolean NOT NULL, lifecycle text NOT NULL, held boolean NOT NULL)');
        $db->owner->exec("INSERT INTO panel_a.driver_envelope_targets VALUES ('42',1,'1',1,true,'live',false)");

        $surface = RuntimeScenario::surface('acme.a');
        $actor = RuntimeScenario::actor();
        $fake->actors->register($actor);
        $fake->surfaces->allow($actor, $surface);
        $fake->surfaces->containment($actor, $surface, AudienceSpec::direct($actor->actor ?? throw new RuntimeException('missing')), AuthorizationDecision::allow('fixture.ok'));
        $handle = $app->make(OperationHandles::class)->forSurface($surface);

        /** @var OutboxRelay $relay */
        $relay = $app->make(OutboxRelay::class);

        $surfaces = $app->make(SurfaceInstances::class);
        expect($surfaces->create($handle, new CommandEnvelope(
            key: new CommandKey('outbox.surface.init.0001'),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'host.client', 'sockit.surfaces.create'),
            digest: $surfaces->digest($handle, 'create'),
        ))->isSuccess())->toBeTrue();
        $surfaceInitDeliveries = $relay->poll($handle);
        expect($surfaceInitDeliveries)->toHaveCount(1)
            ->and($surfaceInitDeliveries[0]->status)->toBe('confirmed', json_encode($surfaceInitDeliveries, JSON_THROW_ON_ERROR));
        $delivered = [];

        $posts = $app->make(Posts::class);
        $postCreate = new PostCommand(surface: $surface, body: 'Outbox post body', audience: AudienceSpec::direct($actor->actor ?? throw new RuntimeException('missing')), publish: true);
        $postRes = $posts->create($handle, $postCreate, new CommandEnvelope(
            key: new CommandKey('outbox.post.create.0001'),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'host.client', 'posts.create'),
            digest: $posts->digest($handle, $postCreate),
        ));
        expect($postRes->isPublished())->toBeTrue();
        $postRef = $postRes->operation->resource ?? throw new RuntimeException('missing post ref');
        $firstPostDeliveries = $relay->poll($handle);
        expect($firstPostDeliveries)->toHaveCount(1)
            ->and($firstPostDeliveries[0]->isSuccess())->toBeTrue();

        $postEdit = new PostCommand(surface: $surface, body: 'Outbox post edited', audience: $postCreate->audience, publish: true, resource: $postRef);
        expect($posts->edit($handle, $postEdit, new CommandEnvelope(
            key: new CommandKey('outbox.post.edit.000002'),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'host.client', 'posts.edit'),
            digest: $posts->digest($handle, $postEdit, new Revision(1)),
            expectedRevision: new Revision(1),
        ))->isPublished())->toBeTrue();

        $groups = $app->make(Groups::class);
        $groupCmd = new GroupCommand(joinPolicy: JoinPolicy::Auto, name: 'Outbox Group');
        $groupRes = $groups->create($handle, $groupCmd, new CommandEnvelope(
            key: new CommandKey('outbox.group.create.001'),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'host.client', 'groups.create'),
            digest: $groups->digest($handle, $groupCmd),
        ));
        expect($groupRes->isSuccess())->toBeTrue();
        $groupRef = $groupRes->resource ?? throw new RuntimeException('missing group ref');

        $reactions = $app->make(Reactions::class);
        $reactionTarget = new TargetRef(host: new HostEntityRef('article', '42'), incarnation: new Incarnation(1));
        $reactionCmd = new ReactionCommand(surface: $surface, target: $reactionTarget, kind: 'like');
        $reactionRes = $reactions->add($handle, $reactionCmd, new CommandEnvelope(
            key: new CommandKey('outbox.reaction.add.0001'),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'host.client', 'reactions.add'),
            digest: $reactions->digest($handle, $reactionCmd, 'add'),
        ));
        expect($reactionRes->isSuccess())->toBeTrue();
        $reactionRef = $reactionRes->resource ?? throw new RuntimeException('missing reaction ref');

        $results = $relay->poll($handle);
        expect($results)->toHaveCount(3);
        foreach ($results as $delivery) {
            expect($delivery->status)->toBe('confirmed', json_encode($results, JSON_THROW_ON_ERROR))
                ->and($delivery->isSuccess())->toBeTrue();
        }
        expect($delivered)->toBe(['posts.published', 'posts.edited', 'groups.created', 'reactions.added']);

        // Append a forged cross-resource event referencing a non-existent Post UUID.
        $forgedRef = new ResourceRef(panel: $surface->panel, kind: ResourceKind::Post, id: Ids::uuid7());
        $ownerConn = $app->make(OwnerStorage::class)->forHandle($handle);
        $outboxStore = new OutboxStore(owner: $ownerConn, config: $app->make(SocKitConfig::class)->events);
        $appendPostEvent = static function (string $type, ResourceRef $ref, int $rev, int $privRev, AudienceSpec $spec, ?int $hostPrivacy = null) use ($ownerConn, $outboxStore, $handle): void {
            $ownerConn->transaction(function () use ($outboxStore, $handle, $type, $ref, $rev, $privRev, $spec, $hostPrivacy): void {
                $outboxStore->append(
                    event: new EventEnvelope(
                        eventId: Ids::uuid7(),
                        sourceInstallation: $handle->actor->installation,
                        panel: $handle->surface->panel,
                        sourceGeneration: '1',
                        surface: $handle->surface,
                        sourceRevision: new Revision($rev),
                        privacyRevision: new Revision($privRev),
                        eventType: $type,
                        occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                        payload: ['post' => $ref],
                        audience: $spec,
                        target: $hostPrivacy === null ? null : new TargetRef($handle->surface->host, $handle->surface->incarnation),
                        version: new WireVersion(major: 1, minor: $hostPrivacy === null ? 0 : 1),
                        targetPrivacyRevision: $hostPrivacy === null ? null : new Revision($hostPrivacy),
                    ),
                    consumers: ['acme.inbox'],
                );
            });
        };
        $actorSpec = AudienceSpec::direct($actor->actor ?? throw new RuntimeException('missing'));
        $appendPostEvent('posts.published', $forgedRef, 1, 1, $actorSpec);

        $forgedResults = $relay->poll($handle);
        expect($forgedResults)->toHaveCount(1)
            ->and($forgedResults[0]->status)->toBe('quarantine')
            ->and($forgedResults[0]->problem)->toBe(ProblemCode::ContentHidden);

        // Stale revision event for an edited post (rev 1 event when post is now at rev 2) is quarantined.
        $appendPostEvent('posts.published', $postRef, 1, 2, $actorSpec, hostPrivacy: 1);
        expect($relay->poll($handle)[0]->status)->toBe('quarantine');

        // Matching content with an obsolete privacy revision cannot be delivered either.
        $appendPostEvent('posts.published', $postRef, 2, 1, $actorSpec, hostPrivacy: 1);
        $stale = $relay->poll($handle);
        expect($stale[0]->status)->toBe('quarantine')->and($stale[0]->problem)->toBe(ProblemCode::ContentHidden)
            ->and($delivered)->toBe(['posts.published', 'posts.edited', 'groups.created', 'reactions.added']);

        // Narrowing audience mismatch is quarantined even if sourceRevision matches.
        $otherActorSpec = AudienceSpec::direct(RuntimeScenario::actor('99')->actor ?? throw new RuntimeException('missing'));
        $appendPostEvent('posts.published', $postRef, 2, 2, $otherActorSpec);
        expect($relay->poll($handle)[0]->status)->toBe('quarantine');

        // Hiding a post rejects any queued posts.published event even with matching current revision.
        $hideTransition = new PostTransition(surface: $surface, resource: $postRef, action: 'hide', reason: 'moderation.hide');
        expect($posts->transition($handle, $hideTransition, new CommandEnvelope(
            key: new CommandKey('outbox.post.hide.0003'),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'host.client', 'posts.hide'),
            digest: $posts->transitionDigest($handle, $hideTransition, new Revision(2)),
            expectedRevision: new Revision(2),
        ))->operation->isSuccess())->toBeTrue();
        expect($relay->poll($handle)[0]->status)->toBe('confirmed'); // posts.hidden itself is delivered
        $appendPostEvent('posts.published', $postRef, 3, 3, $actorSpec);
        expect($relay->poll($handle)[0]->status)->toBe('quarantine');

        // Restoring returns post to visible rev 4.
        $restoreTransition = new PostTransition(surface: $surface, resource: $postRef, action: 'restore', reason: 'moderation.restore');
        expect($posts->transition($handle, $restoreTransition, new CommandEnvelope(
            key: new CommandKey('outbox.post.restore.0004'),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'host.client', 'posts.restore'),
            digest: $posts->transitionDigest($handle, $restoreTransition, new Revision(3)),
            expectedRevision: new Revision(3),
        ))->operation->isSuccess())->toBeTrue();
        expect($relay->poll($handle)[0]->status)->toBe('confirmed');

        // Current content cannot authorize delivery after the host changes its privacy revision.
        $postAfterRestore = new PostCommand(surface: $surface, body: 'Outbox host privacy changed', audience: $actorSpec, publish: true);
        expect($posts->create($handle, $postAfterRestore, new CommandEnvelope(
            key: new CommandKey('outbox.post.host-privacy.01'),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'host.client', 'posts.create'),
            digest: $posts->digest($handle, $postAfterRestore),
        ))->isPublished())->toBeTrue();
        $db->owner->exec("UPDATE panel_a.driver_envelope_targets SET privacy = 2 WHERE id = '42'");
        $hostDrift = $relay->poll($handle);
        expect($hostDrift)->toHaveCount(1)
            ->and($hostDrift[0]->status)->toBe('quarantine')
            ->and($hostDrift[0]->problem)->toBe(ProblemCode::ContentHidden);

        foreach (['posts.held', 'posts.rejected'] as $eventType) {
            $appendPostEvent($eventType, $postRef, 4, 4, $actorSpec, hostPrivacy: 2);
            $invalidState = $relay->poll($handle);
            expect($invalidState)->toHaveCount(1)
                ->and($invalidState[0]->problem)->toBe(ProblemCode::ContentHidden);
        }

        // Stale Group sourceRevision is quarantined.
        $ownerConn->transaction(function () use ($outboxStore, $handle, $groupRef, $actorSpec): void {
            $outboxStore->append(
                event: new EventEnvelope(
                    eventId: Ids::uuid7(),
                    sourceInstallation: $handle->actor->installation,
                    panel: $handle->surface->panel,
                    sourceGeneration: '1',
                    surface: $handle->surface,
                    sourceRevision: new Revision(99),
                    privacyRevision: new Revision(99),
                    eventType: 'groups.created',
                    occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                    payload: ['group' => $groupRef],
                    audience: $actorSpec,
                ),
                consumers: ['acme.inbox'],
            );
        });
        expect($relay->poll($handle)[0]->status)->toBe('quarantine');

        // Reaction with mismatched target identity or stale active state is quarantined.
        $wrongTarget = new TargetRef(host: new HostEntityRef('article', '999'), incarnation: new Incarnation(1));
        $ownerConn->transaction(function () use ($outboxStore, $handle, $reactionRef, $actorSpec, $wrongTarget): void {
            $outboxStore->append(
                event: new EventEnvelope(
                    eventId: Ids::uuid7(),
                    sourceInstallation: $handle->actor->installation,
                    panel: $handle->surface->panel,
                    sourceGeneration: '1',
                    surface: $handle->surface,
                    sourceRevision: new Revision(1),
                    privacyRevision: new Revision(1),
                    eventType: 'reactions.added',
                    occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                    payload: ['reaction' => $reactionRef],
                    audience: $actorSpec,
                    target: $wrongTarget,
                ),
                consumers: ['acme.inbox'],
            );
        });
        expect($relay->poll($handle)[0]->status)->toBe('quarantine');

        // Bind an explicit host OutboxResourceGuard SPI that denies a legitimate post using OutboxRecord + ResourceContext.
        $app->instance(OutboxResourceGuard::class, new class implements OutboxResourceGuard
        {
            public function allows(OutboxRecord $record, ResourceContext $current): bool
            {
                return false;
            }
        });
        $appendPostEvent('posts.published', $postRef, 4, 4, $actorSpec, hostPrivacy: 2);
        $guardDeniedResults = $relay->poll($handle);
        expect($guardDeniedResults)->toHaveCount(1)
            ->and($guardDeniedResults[0]->status)->toBe('quarantine')
            ->and($guardDeniedResults[0]->problem)->toBe(ProblemCode::ContentHidden);
    } finally {
        $db->cleanup();
        if ($previousDb !== null) {
            DB::swap($previousDb);
        } else {
            DB::clearResolvedInstance('db');
        }
        $app->flush();
    }
})->with(['legacy' => false, 'runner' => true]);
