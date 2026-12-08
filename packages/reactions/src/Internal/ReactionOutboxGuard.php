<?php

declare(strict_types=1);

namespace SocKit\Reactions\Internal;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Operations\Data\OutboxRecord;
use SocKit\Operations\Data\ResourceContext;
use SocKit\Support\Enums\ResourceKind;

#[Internal]
final readonly class ReactionOutboxGuard implements OutboxResourceGuard
{
    public function __construct(private Application $app) {}

    public function allows(OutboxRecord $record, ResourceContext $current): bool
    {
        $handle = $current->handle;
        $event = $record->event;
        $resource = $record->resource;
        if ($resource->kind !== ResourceKind::Reaction || ! $resource->panel->equals($handle->surface->panel) || $event->target === null) {
            return false;
        }
        $storage = $handle->panel->storage;
        if (! in_array('sockit.reactions', $handle->panel->modules, true) || ! isset($storage->tables['reactions'])) {
            return false;
        }
        $table = ($storage->schema === null ? '' : $storage->schema.'.').$storage->tables['reactions'];
        $row = $this->app->make(ConnectionResolverInterface::class)
            ->connection($storage->connection)
            ->table($table)
            ->where([
                'id' => $resource->id,
                'installation' => $handle->actor->installation->id,
                'panel' => $handle->surface->panel->value,
                'surface_kind' => $handle->surface->kind->value,
                'host_type' => $handle->surface->host->type,
                'host_key' => $handle->surface->host->value,
                'surface_incarnation' => $handle->surface->incarnation->value,
            ])
            ->first(['target_type', 'target_key', 'target_incarnation', 'revision', 'active']);
        if ($row === null) {
            return false;
        }
        if (($row->target_type ?? null) !== $event->target->host->type
            || ($row->target_key ?? null) !== $event->target->host->value
            || ($row->target_incarnation ?? null) !== $event->target->incarnation->value
            || ($row->revision ?? null) !== $event->sourceRevision->value) {
            return false;
        }
        if (in_array($event->eventType, ['reactions.added', 'reactions.removed'], true)) {
            return (bool) ($row->active ?? false) === ($event->eventType === 'reactions.added');
        }

        return true;
    }
}
