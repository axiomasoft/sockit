<?php

declare(strict_types=1);

namespace SocKit\Posts\Internal;

use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Operations\Data\OutboxRecord;
use SocKit\Operations\Data\ResourceContext;
use SocKit\Operations\OperationHandles;
use SocKit\Posts\Enums\PublicationState;
use SocKit\Support\CanonicalJson;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Enums\ResourceKind;

#[Internal]
final readonly class PostOutboxGuard implements OutboxResourceGuard
{
    public function __construct(private Application $app) {}

    public function allows(OutboxRecord $record, ResourceContext $current): bool
    {
        $handle = $current->handle;
        $event = $record->event;
        $resource = $record->resource;
        if ($resource->kind !== ResourceKind::Post || ! $resource->panel->equals($handle->surface->panel)) {
            return false;
        }
        $store = new PostStore($this->app);
        if (! in_array('sockit.posts', $handle->panel->modules, true) || ! isset($handle->panel->storage->tables['posts'])) {
            return false;
        }
        $surfaceDigest = hash('sha256', CanonicalJson::encode($handle->surface->toWire()));
        $columns = $this->app->make(OperationHandles::class)->readOwner($handle, static function () use ($store, $handle, $resource, $surfaceDigest): ?array {
            $row = $store->table($handle, 'posts')
                ->where('id', $resource->id)
                ->where($store->identity($handle))
                ->where('surface_digest', $surfaceDigest)
                ->first(['content_state', 'visibility', 'publication_state', 'revision', 'privacy_revision', 'audience', 'author_ref']);

            return $row === null ? null : $store->columns($row);
        });
        if ($columns === null) {
            return false;
        }
        if (($columns['revision'] ?? null) !== $event->sourceRevision->value
            || ($columns['privacy_revision'] ?? null) !== $event->privacyRevision->value) {
            return false;
        }
        if (($columns['content_state'] ?? null) !== 'retained') {
            return $event->eventType === 'posts.erased';
        }
        if (($columns['visibility'] ?? null) === 'deleted') {
            return in_array($event->eventType, ['posts.deleted', 'posts.erased'], true);
        }
        if (($columns['visibility'] ?? null) === 'hidden') {
            return $event->eventType === 'posts.hidden';
        }
        if (($columns['visibility'] ?? null) !== 'visible') {
            return false;
        }
        $publication = $columns['publication_state'] ?? null;
        $moderatedState = match ($event->eventType) {
            'posts.held' => PublicationState::Held->value,
            'posts.rejected' => PublicationState::Rejected->value,
            default => null,
        };
        if ($moderatedState !== null) {
            return $publication === $moderatedState && is_string($columns['author_ref'] ?? null)
                && $event->audience == AudienceSpec::direct(ActorRef::fromWire($columns['author_ref']));
        }
        if (in_array($event->eventType, ['posts.published', 'posts.edited', 'posts.restored', 'posts.audience_changed'], true)) {
            $storedAudience = is_string($columns['audience'] ?? null)
                ? AudienceSpec::fromWire($store->object($columns['audience']))
                : null;
            if ($storedAudience == null || $storedAudience != $event->audience) {
                return false;
            }
            if (in_array($event->eventType, ['posts.published', 'posts.edited'], true) && $publication !== PublicationState::Published->value) {
                return false;
            }
        }

        return true;
    }
}
