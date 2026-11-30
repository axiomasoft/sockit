<?php

declare(strict_types=1);

namespace SocKit\Posts;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Api;
use SocKit\Actors\ActorContexts;
use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Exceptions\ActorContextMismatchException;
use SocKit\Errors\Contracts\ProvidesProblem;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Errors\Exceptions\SocKitException;
use SocKit\Operations\Data\CommandEnvelope;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\Data\OperationResult;
use SocKit\Operations\OperationHandles;
use SocKit\Operations\Operations;
use SocKit\Panels\PanelDefinitions;
use SocKit\Posts\Data\FeedPage;
use SocKit\Posts\Data\FeedQuery;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Data\PostResult;
use SocKit\Posts\Data\PostTransition;
use SocKit\Posts\Data\PostView;
use SocKit\Posts\Enums\PublicationState;
use SocKit\Posts\Internal\PostEraseMutation;
use SocKit\Posts\Internal\PostException;
use SocKit\Posts\Internal\PostFeed;
use SocKit\Posts\Internal\PostLifecycleMutation;
use SocKit\Posts\Internal\PostMutation;
use SocKit\Posts\Internal\PostStore;
use SocKit\Support\CanonicalJson;
use SocKit\Support\Data\CommandKey;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Support\Data\PayloadDigest;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Data\Revision;
use SocKit\Support\Enums\ResourceKind;
use SocKit\Support\Exceptions\InvalidPayloadException;
use SocKit\Surfaces\Data\Incarnation;
use SocKit\Surfaces\Data\SurfaceKindId;
use SocKit\Surfaces\Data\SurfaceRef;

/** Bind ContentSafety/MediaResolver explicitly as scoped adapters. No safety binding means no-prescreen;
 * a configured unavailable/error/unknown adapter denies. Media refs always require their resolver.
 * Drafts use audience=null for the trusted actor-only default (including unknown age).
 * Reuse the original key/digest after a lost response; CAS conflicts are never retried automatically.
 */
#[Api(since: '1.0')]
final readonly class Posts
{
    public function __construct(private Application $app, private Operations $operations) {}

    public function digest(OperationHandle $handle, PostCommand $post, ?Revision $expectedRevision = null): PayloadDigest
    {
        return $this->operations->digest(handle: $handle, mutation: new PostMutation(app: $this->app, post: $post), expectedRevision: $expectedRevision);
    }

    public function create(OperationHandle $handle, PostCommand $post, CommandEnvelope $command): PostResult
    {
        return $this->execute(handle: $handle, post: $post, command: $command, create: true);
    }

    public function edit(OperationHandle $handle, PostCommand $post, CommandEnvelope $command): PostResult
    {
        return $this->execute(handle: $handle, post: $post, command: $command, create: false);
    }

    public function transitionDigest(OperationHandle $handle, PostTransition $transition, Revision $expectedRevision): PayloadDigest
    {
        return $this->operations->digest(handle: $handle, mutation: new PostLifecycleMutation($this->app, $transition), expectedRevision: $expectedRevision);
    }

    public function transition(OperationHandle $handle, PostTransition $transition, CommandEnvelope $command): PostResult
    {
        if ($command->expectedRevision === null) {
            return new PostResult(OperationResult::rejected(ProblemCode::PayloadInvalid), null);
        }

        return $this->result($handle, $this->operations->execute(handle: $handle, command: $command, mutation: new PostLifecycleMutation($this->app, $transition)));
    }

    /** Current hard guards, stored audience, publication and safety protect every historical body too. */
    public function read(OperationHandle $handle, ResourceRef $resource): PostView
    {
        $store = new PostStore($this->app);

        return $store->guardedView(handle: $handle, resource: $resource);
    }

    /** Batch read using AudienceGate::readMany() while enforcing full per-post surface, target, and revision guards.
     * @param list<string|ResourceRef> $postIds
     * @return array<string, PostView> */
    public function readMany(array $postIds, ActorContext $actor): array
    {
        $currentActor = $this->app->make(ActorContexts::class)->current();
        if ($actor != $currentActor) {
            throw new ActorContextMismatchException('Supplied actor context does not match the current trusted actor');
        }
        if ($postIds === []) {
            return [];
        }
        $orderedIds = [];
        $seen = [];
        $panelHints = [];
        $queryableIds = [];
        foreach ($postIds as $item) {
            if ($item instanceof ResourceRef) {
                if ($item->kind !== ResourceKind::Post) {
                    throw new InvalidPayloadException('Expected post resource reference');
                }
                $id = $item->id;
                $panelHints[$id] = $item->panel->value;
            } elseif ($item !== '') {
                $id = $item;
            } else {
                throw new InvalidPayloadException('Invalid post identifier in batch read');
            }
            if (isset($seen[$id])) {
                throw new InvalidPayloadException('Duplicate post identifier in batch read');
            }
            $seen[$id] = true;
            $orderedIds[] = $id;
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id) === 1) {
                $queryableIds[] = $id;
            }
        }
        if ($queryableIds === []) {
            return [];
        }

        $store = new PostStore($this->app);
        $handles = $this->app->make(OperationHandles::class);
        $connections = $this->app->make(ConnectionResolverInterface::class);
        /** @var array<string, array{surface: SurfaceRef, refs: list<ResourceRef>}> $surfaceGroups */
        $surfaceGroups = [];
        foreach ($this->app->make(PanelDefinitions::class)->all() as $panel) {
            if (! in_array('sockit.posts', $panel->modules, true) || ! isset($panel->storage->tables['posts'])) {
                continue;
            }
            $conn = $connections->connection($panel->storage->connection);
            if ($conn->transactionLevel() !== 0) {
                throw new PostException(ProblemCode::ConfigurationInvalid);
            }
            $targetIds = array_values(array_filter(
                $queryableIds,
                static fn (string $id): bool => ! isset($panelHints[$id]) || $panelHints[$id] === $panel->id->value,
            ));
            if ($targetIds === []) {
                continue;
            }
            $table = ($panel->storage->schema === null ? '' : $panel->storage->schema.'.').$panel->storage->tables['posts'];
            $rows = $conn->table($table)
                ->where('installation', $actor->installation->id)
                ->where('panel', $panel->id->value)
                ->whereIn('id', $targetIds)
                ->get(['id', 'surface_kind', 'host_type', 'host_key', 'surface_incarnation']);
            foreach ($rows as $raw) {
                $row = $store->columns($raw);
                $id = $store->text($row, 'id');
                $kind = $store->text($row, 'surface_kind');
                $hostType = $store->text($row, 'host_type');
                $hostKey = $store->text($row, 'host_key');
                $incarnation = $store->integer($row, 'surface_incarnation');
                $groupKey = CanonicalJson::encode([
                    'panel' => $panel->id->value,
                    'kind' => $kind,
                    'host_type' => $hostType,
                    'host_key' => $hostKey,
                    'incarnation' => $incarnation,
                ]);
                if (! isset($surfaceGroups[$groupKey])) {
                    $surfaceGroups[$groupKey] = [
                        'surface' => new SurfaceRef(
                            panel: $panel->id,
                            kind: new SurfaceKindId($kind),
                            host: new HostEntityRef(type: $hostType, value: $hostKey),
                            incarnation: new Incarnation($incarnation),
                        ),
                        'refs' => [],
                    ];
                }
                $surfaceGroups[$groupKey]['refs'][] = new ResourceRef(panel: $panel->id, kind: ResourceKind::Post, id: $id);
            }
        }

        $collected = [];
        foreach ($surfaceGroups as $group) {
            try {
                $handle = $handles->forSurface($group['surface']);
                if ($handle->actor != $actor) {
                    throw new ActorContextMismatchException('Supplied actor context does not match the current trusted actor');
                }
                foreach ($store->guardedViewMany(handle: $handle, resources: $group['refs']) as $id => $view) {
                    $collected[$id] = $view;
                }
            } catch (PostException|SocKitException $exception) {
                if ($exception instanceof ActorContextMismatchException
                    || in_array($exception->problem(), [ProblemCode::ProviderUnavailable, ProblemCode::PayloadInvalid, ProblemCode::ConfigurationInvalid], true)) {
                    throw $exception;
                }
            }
        }

        $ordered = [];
        foreach ($orderedIds as $id) {
            if (isset($collected[$id])) {
                $ordered[$id] = $collected[$id];
            }
        }

        return $ordered;
    }

    public function eraseDigest(OperationHandle $handle, ResourceRef $resource, Revision $expectedRevision): PayloadDigest
    {
        return $this->operations->digest(handle: $handle, mutation: new PostEraseMutation($this->app, $resource), expectedRevision: $expectedRevision);
    }

    /** Atomically erase a post and redact all historical revision bodies, media refs, and reasons while preserving audit history. */
    public function erase(OperationHandle $handle, ResourceRef $resource, ?CommandEnvelope $command = null): PostResult
    {
        try {
            if ($command === null) {
                $store = new PostStore($this->app);
                $row = $store->retained(handle: $handle, resource: $resource, allowDeleted: true);
                $revision = new Revision($store->integer($row, 'revision'));
                $command = new CommandEnvelope(
                    key: new CommandKey('posts.erase.'.$resource->id.'.v'.$revision->value),
                    namespace: new CommandNamespace(installation: $handle->actor->installation, panel: $handle->surface->panel, integration: 'sockit.posts.erase', commandType: 'posts.erase'),
                    digest: $this->eraseDigest(handle: $handle, resource: $resource, expectedRevision: $revision),
                    expectedRevision: $revision,
                );
            } elseif ($command->expectedRevision === null) {
                return new PostResult(OperationResult::rejected(ProblemCode::PayloadInvalid), null);
            }

            return $this->result($handle, $this->operations->execute(handle: $handle, command: $command, mutation: new PostEraseMutation($this->app, $resource)));
        } catch (\Throwable $error) {
            return new PostResult(OperationResult::rejected($error instanceof ProvidesProblem ? $error->problem() : ProblemCode::ProviderUnavailable), null);
        }
    }

    /** Current sampled reads, never a historical snapshot. Refresh to see new publications above the cursor. */
    public function feed(OperationHandle $handle, FeedQuery $query): FeedPage
    {
        return new PostFeed($this->app)->read($handle, $query);
    }

    public function revision(OperationHandle $handle, ResourceRef $resource, Revision $revision): PostView
    {
        $store = new PostStore($this->app);

        return $store->guardedView(handle: $handle, resource: $resource, revision: $revision);
    }

    /** Lookup protects resource/revision metadata through kernel target capabilities, without an owner shortcut. */
    public function lookup(OperationHandle $handle, CommandNamespace $namespace, CommandKey $key): ?PostResult
    {
        try {
            new PostStore($this->app)->outside($handle);
            if (! in_array($namespace->commandType, ['posts.create', 'posts.edit', 'posts.publish', 'posts.hold', 'posts.reject', 'posts.hide', 'posts.restore', 'posts.delete', 'posts.erase', 'posts.audience'], true)) {
                return new PostResult(OperationResult::rejected(ProblemCode::PayloadInvalid), null);
            }
            $result = $this->operations->lookup(handle: $handle, namespace: $namespace, key: $key);

            return $result === null ? null : $this->result($handle, $result);
        } catch (\Throwable $error) {
            return new PostResult(OperationResult::rejected($error instanceof ProvidesProblem ? $error->problem() : ProblemCode::ProviderUnavailable), null);
        }
    }

    private function execute(OperationHandle $handle, PostCommand $post, CommandEnvelope $command, bool $create): PostResult
    {
        try {
            if ($create !== ($post->resource === null) || $create !== ($command->expectedRevision === null)) {
                return new PostResult(OperationResult::rejected(ProblemCode::PayloadInvalid), null);
            }

            return $this->result($handle, $this->operations->execute(handle: $handle, command: $command, mutation: new PostMutation(app: $this->app, post: $post)));
        } catch (\Throwable $error) {
            return new PostResult(OperationResult::rejected($error instanceof ProvidesProblem ? $error->problem() : ProblemCode::ProviderUnavailable), null);
        }
    }

    private function result(OperationHandle $handle, OperationResult $result): PostResult
    {
        if (! $result->isSuccess() || $result->resource === null || $result->revision === null) {
            return new PostResult($result, null);
        }
        // Return the publication state of the acknowledged revision, never substitute the latest edit.
        $store = new PostStore($this->app);
        $row = $store->table($handle, 'post_revisions')->where('post_id', $result->resource->id)->where('revision', $result->revision->value)->first();
        if ($row === null) {
            return new PostResult(OperationResult::rejected(ProblemCode::ProviderUnavailable), null);
        }

        return new PostResult($result, PublicationState::from($store->text($store->columns($row), 'publication_state')), $store->text($store->columns($row), 'visibility'));
    }
}
