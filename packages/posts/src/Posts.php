<?php

declare(strict_types=1);

namespace SocKit\Posts;

use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Api;
use SocKit\Errors\Contracts\ProvidesProblem;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Operations\Data\CommandEnvelope;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\Data\OperationResult;
use SocKit\Operations\Operations;
use SocKit\Posts\Data\FeedPage;
use SocKit\Posts\Data\FeedQuery;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Data\PostResult;
use SocKit\Posts\Data\PostTransition;
use SocKit\Posts\Data\PostView;
use SocKit\Posts\Enums\PublicationState;
use SocKit\Posts\Internal\PostEraseMutation;
use SocKit\Posts\Internal\PostFeed;
use SocKit\Posts\Internal\PostLifecycleMutation;
use SocKit\Posts\Internal\PostMutation;
use SocKit\Posts\Internal\PostStore;
use SocKit\Support\Data\CommandKey;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\PayloadDigest;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Data\Revision;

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
     * @param list<ResourceRef> $resources
     * @return array<string, PostView> */
    public function readMany(OperationHandle $handle, array $resources): array
    {
        $store = new PostStore($this->app);

        return $store->guardedViewMany(handle: $handle, resources: $resources);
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
