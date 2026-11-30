<?php

declare(strict_types=1);

namespace SocKit\Posts\Internal;

use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Operations\Data\EventEnvelope;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Support\CanonicalJson;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Enums\ResourceKind;

#[Internal]
final readonly class PostOutboxGuard implements OutboxResourceGuard
{
    public function __construct(private Application $app) {}

    public function allows(OperationHandle $handle, EventEnvelope $event, string $key, ResourceRef $resource): bool
    {
        if ($resource->kind !== ResourceKind::Post || ! $resource->panel->equals($handle->surface->panel)) {
            return false;
        }
        $store = new PostStore($this->app);
        if (! in_array('sockit.posts', $handle->panel->modules, true) || ! isset($handle->panel->storage->tables['posts'])) {
            return false;
        }
        $surfaceDigest = hash('sha256', CanonicalJson::encode($handle->surface->toWire()));
        $row = $store->table($handle, 'posts')
            ->where('id', $resource->id)
            ->where($store->identity($handle))
            ->where('surface_digest', $surfaceDigest)
            ->first(['content_state', 'visibility']);
        if ($row === null) {
            return false;
        }
        $columns = $store->columns($row);
        if (($columns['content_state'] ?? null) !== 'retained') {
            return $event->eventType === 'posts.erased';
        }
        if (($columns['visibility'] ?? null) === 'deleted') {
            return in_array($event->eventType, ['posts.deleted', 'posts.erased'], true);
        }

        return true;
    }
}
