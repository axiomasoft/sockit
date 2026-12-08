<?php

declare(strict_types=1);

namespace SocKit\Operations\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use SocKit\Operations\Data\OutboxRecord;
use SocKit\Operations\Data\ResourceContext;

/** Current owner verification for domain resource references carried in outbox event payloads. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OutboxResourceGuard
{
    public function allows(OutboxRecord $record, ResourceContext $current): bool;
}
