<?php

declare(strict_types=1);

namespace SocKit\Reactions\Internal;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Operations\Data\EventEnvelope;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Enums\ResourceKind;

#[Internal]
final readonly class ReactionOutboxGuard implements OutboxResourceGuard
{
    public function __construct(private Application $app) {}

    public function allows(OperationHandle $handle, EventEnvelope $event, string $key, ResourceRef $resource): bool
    {
        if ($resource->kind !== ResourceKind::Reaction || ! $resource->panel->equals($handle->surface->panel)) {
            return false;
        }
        $storage = $handle->panel->storage;
        if (! in_array('sockit.reactions', $handle->panel->modules, true) || ! isset($storage->tables['reactions'])) {
            return false;
        }
        $table = ($storage->schema === null ? '' : $storage->schema.'.').$storage->tables['reactions'];

        return $this->app->make(ConnectionResolverInterface::class)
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
            ->exists();
    }
}
