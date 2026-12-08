<?php

declare(strict_types=1);

namespace SocKit\Posts\Internal;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Audience\Data\AudienceSubject;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Operations\Contracts\OwnerMutation;
use SocKit\Operations\Data\MutationEffect;
use SocKit\Operations\Data\MutationEvent;
use SocKit\Operations\Data\MutationRequest;
use SocKit\Operations\Data\MutationSnapshot;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Data\Revision;
use SocKit\Support\Ids;
use SocKit\Surfaces\Enums\TargetLifecycle;

/** Atomic GDPR/content erasure transitioning current row and redacting all historical revisions. */
#[Internal]
final class PostEraseMutation implements OwnerMutation
{
    /** @var array<string, mixed>|null */
    private ?array $prepared = null;

    /** @var array<string, mixed>|null */
    private ?array $locked = null;

    public function __construct(private readonly Application $app, private readonly ResourceRef $resource) {}

    public function commandType(): string
    {
        return 'posts.erase';
    }

    public function payload(): array
    {
        return ['resource' => $this->resource->toWire()];
    }

    public function request(OperationHandle $handle): MutationRequest
    {
        $store = new PostStore($this->app);
        $store->outside($handle);
        $actor = $handle->actor->actor ?? throw new PostException(ProblemCode::AuthenticationRequired);
        $row = $store->retained(handle: $handle, resource: $this->resource, allowDeleted: true);
        $author = ActorRef::fromWire($store->text($row, 'author_ref'));
        if (! $author->equals($actor)) {
            throw new PostException(ProblemCode::AuthorizationDenied);
        }
        $this->prepared = $row;

        return new MutationRequest(
            action: $this->commandType(),
            subject: new AudienceSubject(
                key: 'posts.owner',
                spec: AudienceSpec::direct($actor),
                author: $author,
                surface: $handle->surface,
                installation: $handle->actor->installation,
            ),
            intent: 'write',
            safety: AuthorizationDecision::allow('posts.explicit_erase'),
            generation: 'posts.erase.v1',
            target: $store->host($handle),
            resource: $this->resource,
        );
    }

    public function lock(OperationHandle $handle): MutationSnapshot
    {
        $this->requireTransaction($handle);
        $store = new PostStore($this->app);
        $row = $store->retained(handle: $handle, resource: $this->resource, lock: true, allowDeleted: true);
        $actor = $handle->actor->actor ?? throw new PostException(ProblemCode::AuthenticationRequired);
        if ($store->text($row, 'author_ref') !== $actor->toWire()) {
            throw new PostException(ProblemCode::AuthorizationDenied);
        }
        if ($this->prepared === null || $store->integer($row, 'revision') !== $store->integer($this->prepared, 'revision')) {
            throw new PostException(ProblemCode::RevisionConflict);
        }
        $this->locked = $row;

        return new MutationSnapshot(
            resource: $this->resource,
            revision: new Revision($store->integer($row, 'revision')),
            lifecycle: TargetLifecycle::Live,
            generation: 'posts.erase.v1',
            safety: AuthorizationDecision::allow('posts.valid_erase'),
        );
    }

    public function persist(OperationHandle $handle, MutationSnapshot $snapshot): MutationEffect
    {
        $this->requireTransaction($handle);
        $store = new PostStore($this->app);
        $row = $this->locked ?? throw new PostException(ProblemCode::PayloadInvalid);
        $revision = ($snapshot->revision ?? throw new PostException(ProblemCode::PayloadInvalid))->next();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $affected = $store->table($handle, 'posts')
            ->where('id', $this->resource->id)
            ->where('revision', $snapshot->revision->value)
            ->where('content_state', 'retained')
            ->update([
                'content_state' => 'erased',
                'visibility' => 'deleted',
                'body' => null,
                'media_refs' => '[]',
                'erased_at' => $now,
                'revision' => $revision->value,
                'privacy_revision' => $revision->value,
                'safety_generation' => $revision->value,
                'updated_at' => $now,
            ]);
        if ($affected !== 1) {
            throw new PostException(ProblemCode::RevisionConflict);
        }

        // Redact all historical revision content/media/free-text reason payloads while preserving audit metadata.
        $store->table($handle, 'post_revisions')
            ->where('post_id', $this->resource->id)
            ->update([
                'body' => null,
                'media_refs' => '[]',
                'reason' => null,
            ]);

        $store->table($handle, 'post_revisions')->insert([
            'id' => Ids::uuid7(),
            'post_id' => $this->resource->id,
            'revision' => $revision->value,
            'actor_ref' => $handle->actor->actor?->toWire(),
            'reason' => null,
            'action' => 'erase',
            'publication_state' => $store->text($row, 'publication_state'),
            'visibility' => 'deleted',
            'audience' => $store->text($row, 'audience'),
            'privacy_revision' => $revision->value,
            'body_format' => $store->text($row, 'body_format'),
            'body' => null,
            'media_refs' => '[]',
            'created_at' => $now,
        ]);

        return new MutationEffect(
            affectedRows: $affected,
            resource: $this->resource,
            newRevision: $revision,
            events: [new MutationEvent(type: 'posts.erased', refs: ['post' => $this->resource])],
        );
    }

    private function requireTransaction(OperationHandle $handle): void
    {
        if ($this->app->make(ConnectionResolverInterface::class)->connection($handle->panel->storage->connection)->transactionLevel() !== 1) {
            throw new PostException(ProblemCode::ConfigurationInvalid);
        }
    }
}
