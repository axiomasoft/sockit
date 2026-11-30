<?php

declare(strict_types=1);

namespace SocKit\Posts\Internal;

use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Posts\Contracts\SubjectEraser;
use SocKit\Posts\Posts;
use SocKit\Support\CanonicalJson;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Enums\ResourceKind;

#[Internal]
final readonly class PostSubjectEraser implements SubjectEraser
{
    public function __construct(private Application $app) {}

    public function eraseSubject(OperationHandle $handle, ActorRef $subject): array
    {
        $store = new PostStore($this->app);
        $store->outside($handle);
        $actor = $handle->actor->actor ?? throw new PostException(ProblemCode::AuthenticationRequired);
        if (! $actor->equals($subject)) {
            throw new PostException(ProblemCode::AuthorizationDenied);
        }
        $surfaceDigest = hash('sha256', CanonicalJson::encode($handle->surface->toWire()));
        $ids = $store->table($handle, 'posts')
            ->where($store->identity($handle))
            ->where('surface_digest', $surfaceDigest)
            ->where('author_ref', $subject->toWire())
            ->where('content_state', 'retained')
            ->orderBy('id')
            ->pluck('id');
        $posts = $this->app->make(Posts::class);
        $results = [];
        foreach ($ids as $id) {
            if (! is_string($id)) {
                continue;
            }
            $results[] = $posts->erase(handle: $handle, resource: new ResourceRef(panel: $handle->surface->panel, kind: ResourceKind::Post, id: $id));
        }

        return $results;
    }
}
