<?php

declare(strict_types=1);

namespace SocKit\Posts\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Posts\Data\PostResult;
use SocKit\Support\Data\ActorRef;

/** Erases all retained posts authored by a subject on the current surface and optionally redacts host media. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SubjectEraser
{
    /** @return list<PostResult> */
    public function eraseSubject(OperationHandle $handle, ActorRef $subject): array;
}
