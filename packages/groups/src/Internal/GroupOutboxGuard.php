<?php

declare(strict_types=1);

namespace SocKit\Groups\Internal;

use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Operations\Data\EventEnvelope;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Enums\ResourceKind;

#[Internal]
final readonly class GroupOutboxGuard implements OutboxResourceGuard
{
    public function __construct(private Application $app) {}

    public function allows(OperationHandle $handle, EventEnvelope $event, string $key, ResourceRef $resource): bool
    {
        if ($resource->kind !== ResourceKind::Group || ! $resource->panel->equals($handle->surface->panel)) {
            return false;
        }
        if (! in_array('sockit.groups', $handle->panel->modules, true) || ! isset($handle->panel->storage->tables['groups'])) {
            return false;
        }
        $store = new GroupStore($this->app);
        $identity = new GroupIdentity($handle->actor->installation, $handle->surface);

        return $store->table($handle)
            ->where('id', $resource->id)
            ->where($identity->columns())
            ->where('surface_digest', $identity->digest())
            ->exists();
    }
}
