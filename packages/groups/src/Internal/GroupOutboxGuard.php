<?php

declare(strict_types=1);

namespace SocKit\Groups\Internal;

use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Operations\Data\OutboxRecord;
use SocKit\Operations\Data\ResourceContext;
use SocKit\Support\Enums\ResourceKind;

#[Internal]
final readonly class GroupOutboxGuard implements OutboxResourceGuard
{
    public function __construct(private Application $app) {}

    public function allows(OutboxRecord $record, ResourceContext $current): bool
    {
        $handle = $current->handle;
        $event = $record->event;
        $resource = $record->resource;
        if ($resource->kind !== ResourceKind::Group || ! $resource->panel->equals($handle->surface->panel)) {
            return false;
        }
        if (! in_array('sockit.groups', $handle->panel->modules, true) || ! isset($handle->panel->storage->tables['groups'])) {
            return false;
        }
        $store = new GroupStore($this->app);
        $identity = new GroupIdentity($handle->actor->installation, $handle->surface);
        $row = $store->table($handle)
            ->where('id', $resource->id)
            ->where($identity->columns())
            ->where('surface_digest', $identity->digest())
            ->first(['revision']);
        if ($row === null) {
            return false;
        }
        $revision = $row->revision ?? null;

        return $revision === $event->sourceRevision->value && $revision === $event->privacyRevision->value;
    }
}
