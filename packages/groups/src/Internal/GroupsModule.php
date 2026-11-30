<?php

declare(strict_types=1);

namespace SocKit\Groups\Internal;

use Packman\Attributes\Internal;
use SocKit\Modules\Contracts\Module;
use SocKit\Modules\ModuleManifest;
use SocKit\Modules\ModuleRegistrar;
use SocKit\Support\Enums\ResourceKind;

#[Internal]
final class GroupsModule implements Module
{
    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(id: 'sockit.groups', databases: ['pgsql']);
    }

    public function register(ModuleRegistrar $registrar): void
    {
        $registrar->feature('groups')->settings(GroupsSettings::class)->schema(InitialSchema::class)
            ->target(alias: 'group', resolver: GroupTarget::class)
            ->target(alias: 'sockit.group', resolver: GroupTarget::class)
            ->outboxResourceGuard(kind: ResourceKind::Group->value, guard: GroupOutboxGuard::class);
    }
}
