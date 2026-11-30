<?php

declare(strict_types=1);

namespace SocKit\Operations\Data;

use Packman\Attributes\Api;
use SocKit\Support\Data\ResourceRef;

#[Api(since: '1.0')]
final readonly class OutboxRecord
{
    public function __construct(
        public EventEnvelope $event,
        public string $key,
        public ResourceRef $resource,
    ) {}
}
