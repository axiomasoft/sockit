<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use SocKit\Actors\Data\ActorContext;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Audience\Data\AudienceVerdict;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Errors\Exceptions\SocKitException;
use SocKit\Operations\Data\CommandEnvelope;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\OperationHandles;
use SocKit\Posts\Contracts\ContentSafety;
use SocKit\Posts\Contracts\MediaResolver;
use SocKit\Posts\Contracts\SubjectEraser;
use SocKit\Posts\Data\FeedQuery;
use SocKit\Posts\Data\MediaReference;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Data\PostResult;
use SocKit\Posts\Enums\PublicationState;
use SocKit\Posts\Enums\SafetyDecision;
use SocKit\Posts\Internal\PostException;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Data\CommandKey;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\Revision;
use SocKit\Support\Exceptions\InvalidPayloadException;
use SocKit\Surfaces\Contracts\TargetResolver;
use SocKit\Surfaces\Data\SurfaceRef;
use SocKit\Surfaces\Data\TargetRef;
use SocKit\Surfaces\Data\TargetResolution;
use SocKit\Tests\Fixtures\Runtime\RuntimeScenario;
use SocKit\Tests\Fixtures\Social\PostLifecycle;
use SocKit\Tests\Fixtures\Social\PostScenario;
use SocKit\Tests\Fixtures\Social\SafetyAdapter;

it('reads posts in batch through AudienceGate::readMany() while filtering unauthorized, held, deleted and denied-media entries', function (): void {
    $s = new PostScenario(feed: ['feed_keys' => ['current' => base64_encode(random_bytes(32))], 'feed_key' => 'current']);
    try {
        $owner = $s->handle->actor;
        $viewer = RuntimeScenario::actor('8');
        $denyMedia = false;
        $revokeReadMidBatch = false;
        $expireHostMidBatch = false;
        $baseAuthorizer = $s->authority;
        $s->app->instance(ActionAuthorizer::class, new class($baseAuthorizer, $revokeReadMidBatch) implements ActionAuthorizer
        {
            private bool $revoked = false;

            public function __construct(private readonly ActionAuthorizer $delegate, public bool &$trigger) {}

            public function decide(ActionRequest $request): AuthorizationDecision
            {
                if ($this->trigger && $request->action === 'posts.read' && $this->revoked) {
                    return AuthorizationDecision::deny('permission.revoked');
                }
                if ($this->trigger && $request->action === 'posts.read') {
                    $this->revoked = true;
                }

                return $this->delegate->decide($request);
            }
        });
        $s->app->instance(MediaResolver::class, new class(static function () use (&$denyMedia): bool {
            return $denyMedia;
        }, $s->app, $expireHostMidBatch) implements MediaResolver
        {
            /** @param Closure(): bool $shouldDeny */
            public function __construct(
                private readonly Closure $shouldDeny,
                private readonly Application $app,
                private bool &$expireHost,
            ) {}

            public function associate(OperationHandle $handle, MediaReference $media): AuthorizationDecision
            {
                if ($this->expireHost && $media->id === 'ok-1') {
                    $expired = new DateTimeImmutable('-5 seconds');
                    $inner = $this->app->make(TargetResolver::class);
                    $this->app->instance(TargetResolver::class, new readonly class($inner, $expired) implements TargetResolver
                    {
                        public function __construct(private TargetResolver $delegate, private DateTimeImmutable $expired) {}

                        public function resolve(ActorContext $actor, SurfaceRef $surface, TargetRef $target): TargetResolution
                        {
                            $res = $this->delegate->resolve($actor, $surface, $target);

                            return new TargetResolution(
                                surface: $res->surface,
                                target: $res->target,
                                installation: $res->installation,
                                read: new AudienceVerdict(
                                    $res->read->decision,
                                    $res->read->reason,
                                    $res->read->policyVersion,
                                    $this->expired,
                                    $res->read->checkpoints,
                                ),
                                write: $res->write,
                                lifecycle: $res->lifecycle,
                                privacyRevision: $res->privacyRevision,
                                generation: $res->generation,
                            );
                        }
                    });
                }

                return (($this->shouldDeny)() && $media->id === 'denied-media')
                    ? AuthorizationDecision::deny('media.denied')
                    : AuthorizationDecision::allow('media.ok');
            }
        });

        $safety = new SafetyAdapter($s->connection(), SafetyDecision::Allow);
        $s->app->instance(ContentSafety::class, $safety);

        $ownerActor = $owner->actor ?? throw new RuntimeException('missing owner actor');
        $viewerActor = $viewer->actor ?? throw new RuntimeException('missing viewer actor');
        $publicSpec = AudienceSpec::direct($ownerActor, $viewerActor);
        $s->fake->surfaces->containment(actor: $owner, surface: $s->handle->surface, proposed: $publicSpec, decision: AuthorizationDecision::allow('fixture.exact_set'));
        $post1 = new PostCommand(surface: $s->handle->surface, body: 'Batch post 1', audience: $publicSpec, publish: true, media: [new MediaReference('media', 'ok-1')]);
        $r1 = $s->posts->create($s->handle, $post1, $s->command($post1, key: 'post.batch.read.0001'));
        expect($r1->isPublished())->toBeTrue();
        $ref1 = $r1->operation->resource ?? throw new RuntimeException('Missing post 1');

        $post2 = new PostCommand(surface: $s->handle->surface, body: 'Batch post 2', audience: $publicSpec, publish: true);
        $r2 = $s->posts->create($s->handle, $post2, $s->command($post2, key: 'post.batch.read.0002'));
        expect($r2->isPublished())->toBeTrue();
        $ref2 = $r2->operation->resource ?? throw new RuntimeException('Missing post 2');

        $directOnly = new PostCommand(surface: $s->handle->surface, body: 'Direct only post', audience: AudienceSpec::direct($ownerActor), publish: true);
        $rDirect = $s->posts->create($s->handle, $directOnly, $s->command($directOnly, key: 'post.batch.read.0003'));
        $refDirect = $rDirect->operation->resource ?? throw new RuntimeException('Missing post 3');

        $deniedMediaPost = new PostCommand(surface: $s->handle->surface, body: 'Denied media post', audience: $publicSpec, publish: true, media: [new MediaReference('media', 'denied-media')]);
        $rDeniedMedia = $s->posts->create($s->handle, $deniedMediaPost, $s->command($deniedMediaPost, key: 'post.batch.read.0004'));
        $refDeniedMedia = $rDeniedMedia->operation->resource ?? throw new RuntimeException('Missing post 4');

        $safety->decision = SafetyDecision::Hold;
        $heldPost = new PostCommand(surface: $s->handle->surface, body: 'Held post', audience: $publicSpec, publish: true);
        $rHeld = $s->posts->create($s->handle, $heldPost, $s->command($heldPost, key: 'post.batch.read.0005'));
        $refHeld = $rHeld->operation->resource ?? throw new RuntimeException('Missing post 5');

        $denyMedia = true;
        $s->fake->surfaces->allow($viewer, $s->handle->surface);
        $s->fake->actors->actingAs($viewer);
        $viewerHandle = $s->app->make(OperationHandles::class)->forSurface($s->handle->surface);

        $batch = $s->posts->readMany([$ref1->id, $ref2->id, $refDirect->id, $refDeniedMedia->id, $refHeld->id], $viewer);
        expect(array_keys($batch))->toBe([$ref1->id, $ref2->id])
            ->and($batch[$ref1->id]->body)->toBe('Batch post 1')
            ->and($batch[$ref1->id]->media)->toHaveCount(1)
            ->and($batch[$ref2->id]->body)->toBe('Batch post 2')
            ->and($s->posts->read($viewerHandle, $ref1)->body)->toBe('Batch post 1');

        expect(fn () => $s->posts->readMany([$ref1->id, $ref1->id], $viewer))->toThrow(InvalidPayloadException::class);

        // Revoking per-post posts.read before final batch check withholds post body.
        $revokeReadMidBatch = true;
        expect($s->posts->readMany([$ref1->id], $viewer))->toBe([]);
        $revokeReadMidBatch = false;

        // Expiring host read grant during media resolution withholds post body in final check.
        $expireHostMidBatch = true;
        expect($s->posts->readMany([$ref1->id], $viewer))->toBe([]);
    } finally {
        $s->cleanup();
    }
});

it('atomically erases multi-revision posts and redacts all historical bodies, media_refs, and reasons while keeping audit metadata', function (): void {
    $s = new PostScenario(feed: ['feed_keys' => ['current' => base64_encode(random_bytes(32))], 'feed_key' => 'current']);
    try {
        $s->app->instance(MediaResolver::class, new class implements MediaResolver
        {
            public function associate(OperationHandle $handle, MediaReference $media): AuthorizationDecision
            {
                return AuthorizationDecision::allow('media.ok');
            }
        });

        $create = new PostCommand(
            surface: $s->handle->surface,
            body: 'Revision 1 secret body',
            audience: AudienceSpec::direct($s->handle->actor->actor ?? throw new RuntimeException('missing actor')),
            publish: true,
            reason: 'host.create.reason',
            media: [new MediaReference('vault', 'm-1')],
        );
        $created = $s->posts->create($s->handle, $create, $s->command($create, key: 'post.erase.create.0001'));
        $ref = $created->operation->resource ?? throw new RuntimeException('Missing post');

        $edit = new PostCommand(
            surface: $s->handle->surface,
            body: 'Revision 2 edited secret body',
            audience: $create->audience,
            publish: true,
            resource: $ref,
            reason: 'host.edit.sensitive.reason',
            media: [new MediaReference('vault', 'm-2')],
        );
        $edited = $s->posts->edit($s->handle, $edit, $s->command($edit, new Revision(1), key: 'post.erase.edit.000002'));
        expect($edited->operation->isSuccess())->toBeTrue();

        $life = new PostLifecycle($s);
        $held = $life->execute($ref, 'hold', 2);
        expect($held->operation->isSuccess())->toBeTrue();

        $capturedEraseRequests = [];
        $delegateAuth = $s->authority;
        $recordErase = static function (ActionRequest $request) use (&$capturedEraseRequests): void {
            $capturedEraseRequests[] = $request;
        };
        $s->app->instance(ActionAuthorizer::class, new readonly class($delegateAuth, $recordErase) implements ActionAuthorizer
        {
            /** @param Closure(ActionRequest): void $record */
            public function __construct(private ActionAuthorizer $delegate, private Closure $record) {}

            public function decide(ActionRequest $request): AuthorizationDecision
            {
                if ($request->action === 'posts.erase') {
                    ($this->record)($request);
                }

                return $this->delegate->decide($request);
            }
        });

        // Non-author erase attempt is denied before permanent redaction.
        $nonAuthor = RuntimeScenario::actor('9');
        $s->fake->surfaces->allow($nonAuthor, $s->handle->surface);
        $s->fake->actors->actingAs($nonAuthor);
        $nonAuthorHandle = $s->app->make(OperationHandles::class)->forSurface($s->handle->surface);
        $deniedErase = $s->posts->erase($nonAuthorHandle, $ref);
        expect($deniedErase->operation->isSuccess())->toBeFalse()
            ->and($deniedErase->operation->problem)->toBe(ProblemCode::AuthorizationDenied)
            ->and($life->row($ref)['content_state'])->toBe('retained');
        $s->fake->actors->actingAs($s->handle->actor);

        $eraseEnvelope = new CommandEnvelope(
            key: new CommandKey('post.erase.explicit'),
            namespace: new CommandNamespace(installation: $s->handle->actor->installation, panel: $s->handle->surface->panel, integration: 'host.client', commandType: 'posts.erase'),
            digest: $s->posts->eraseDigest($s->handle, $ref, new Revision(3)),
            expectedRevision: new Revision(3),
        );
        $erased = $s->posts->erase($s->handle, $ref, $eraseEnvelope);
        expect($erased->operation->isSuccess())->toBeTrue()
            ->and($capturedEraseRequests)->not->toBe([])
            ->and($capturedEraseRequests[0]->resource?->equals($ref))->toBeTrue()
            ->and($capturedEraseRequests[0]->author?->equals($s->handle->actor->actor ?? throw new RuntimeException('missing')))->toBeTrue()
            ->and($erased->operation->revision?->value)->toBe(4)
            ->and($erased->publication)->toBe(PublicationState::Held)
            ->and($erased->visibility)->toBe('deleted');

        $row = $life->row($ref);
        assert(is_string($row['media_refs']));
        expect($row['content_state'])->toBe('erased')
            ->and($row['visibility'])->toBe('deleted')
            ->and($row['erased_at'])->not->toBeNull()
            ->and($row['body'])->toBeNull()
            ->and(json_decode($row['media_refs'], true, flags: JSON_THROW_ON_ERROR))->toBe([]);

        $revisions = $s->connection()->table('panel_a.a_post_revisions')->where('post_id', $ref->id)->orderBy('revision')->get();
        expect($revisions)->toHaveCount(4);
        foreach ($revisions as $rev) {
            assert(is_string($rev->media_refs));
            expect($rev->body)->toBeNull()
                ->and(json_decode($rev->media_refs, true, flags: JSON_THROW_ON_ERROR))->toBe([])
                ->and($rev->reason)->toBeNull()
                ->and($rev->actor_ref)->toBe('user:7')
                ->and($rev->created_at)->not->toBeNull();
        }
        $lastRevision = $revisions->last();
        expect($lastRevision?->action)->toBe('erase')
            ->and($lastRevision?->revision)->toBe(4)
            ->and($lastRevision?->visibility)->toBe('deleted');

        expect(fn () => $s->posts->read($s->handle, $ref))->toThrow(SocKitException::class);
        expect(fn () => $s->posts->revision($s->handle, $ref, new Revision(1)))->toThrow(SocKitException::class);
        expect(fn () => $life->execute($ref, 'restore', 4))->toThrow(PostException::class, 'sockit.content_erased');
        expect($s->posts->feed($s->handle, new FeedQuery(10))->items)->toBe([]);
    } finally {
        $s->cleanup();
    }
});

it('erases all subject-owned retained posts via SubjectEraser SPI and supports custom SubjectEraser overrides', function (): void {
    $s = new PostScenario;
    try {
        $author7 = $s->handle->actor->actor ?? throw new RuntimeException('missing author');
        $otherActor = RuntimeScenario::actor('9');
        $s->fake->surfaces->allow($otherActor, $s->handle->surface);
        $s->fake->surfaces->containment($otherActor, $s->handle->surface, AudienceSpec::direct($otherActor->actor ?? throw new RuntimeException('missing')), AuthorizationDecision::allow('fixture.ok'));
        $s->fake->actors->actingAs($otherActor);
        $otherHandle = $s->app->make(OperationHandles::class)->forSurface($s->handle->surface);
        $s->fake->actors->actingAs($s->handle->actor);

        $p1 = $s->post('Author 7 post 1');
        $p2 = $s->post('Author 7 post 2');
        $ref1 = $s->posts->create($s->handle, $p1, $s->command($p1, key: 'post.subject.erase.01'))->operation->resource ?? throw new RuntimeException('missing p1');
        $ref2 = $s->posts->create($s->handle, $p2, $s->command($p2, key: 'post.subject.erase.02'))->operation->resource ?? throw new RuntimeException('missing p2');

        $pOther = new PostCommand(surface: $otherHandle->surface, body: 'Author 9 retained post', audience: AudienceSpec::direct($otherActor->actor ?? throw new RuntimeException('missing')), publish: true);
        $s->fake->actors->actingAs($otherActor);
        $pOtherCmd = new CommandEnvelope(key: new CommandKey('post.subject.other.01'), namespace: new CommandNamespace(installation: $otherHandle->actor->installation, panel: $otherHandle->surface->panel, integration: 'host.client', commandType: 'posts.create'), digest: $s->posts->digest($otherHandle, $pOther));
        $refOther = $s->posts->create($otherHandle, $pOther, $pOtherCmd)->operation->resource ?? throw new RuntimeException('missing pOther');
        $s->fake->actors->actingAs($s->handle->actor);

        /** @var SubjectEraser $eraser */
        $eraser = $s->app->make(SubjectEraser::class);
        $other = $otherActor->actor ?? throw new RuntimeException('missing author');
        expect(fn () => $eraser->eraseSubject($s->handle, $other))->toThrow(PostException::class);
        $results = $eraser->eraseSubject($s->handle, $author7);
        expect($results)->toHaveCount(2);
        foreach ($results as $result) {
            expect($result->operation->isSuccess())->toBeTrue();
        }

        $life = new PostLifecycle($s);
        expect($life->row($ref1)['content_state'])->toBe('erased')
            ->and($life->row($ref2)['content_state'])->toBe('erased')
            ->and($life->row($refOther)['content_state'])->toBe('retained');

        $recorded = [];
        $recordSubject = static function (string $wire) use (&$recorded): void {
            $recorded[] = $wire;
        };
        $s->app->instance(SubjectEraser::class, new readonly class($recordSubject) implements SubjectEraser
        {
            /** @param Closure(string): void $record */
            public function __construct(private Closure $record) {}

            /** @return list<PostResult> */
            public function eraseSubject(OperationHandle $handle, ActorRef $subject): array
            {
                ($this->record)($subject->toWire());

                return [];
            }
        });
        expect($s->app->make(SubjectEraser::class)->eraseSubject($s->handle, $author7))->toBe([])
            ->and($recorded)->toBe([$author7->toWire()]);
    } finally {
        $s->cleanup();
    }
});
