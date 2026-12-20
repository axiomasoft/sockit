<?php

declare(strict_types=1);

namespace SocKit\Operations\Contracts;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Support\Data\CommandNamespace;

/**
 * Optional scoped host adapter. Start one root transaction on the supplied owner connection,
 * establish the trusted local context and invoke work once, synchronously, on its write PDO.
 * Commit before returning the exact materialized result. On failure roll back and rethrow.
 * Never reconnect, retry, defer work or resolve remote authority inside the transaction.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OwnerTransactionRunner
{
    /** Short local selection. Any locks end before the next admission check.
     * @param Closure(): mixed $read */
    public function read(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $read): mixed;

    /** READ COMMITTED for both receipt arbitration and mutations.
     * @param Closure(): mixed $write */
    public function transaction(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $write): mixed;
}
