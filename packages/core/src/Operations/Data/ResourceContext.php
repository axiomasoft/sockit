<?php

declare(strict_types=1);

namespace SocKit\Operations\Data;

use Packman\Attributes\Api;
use SocKit\Surfaces\Data\SurfaceInstance;

#[Api(since: '1.0')]
final readonly class ResourceContext
{
    public function __construct(
        public OperationHandle $handle,
        public SurfaceInstance $surface,
    ) {}
}
