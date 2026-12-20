<?php

declare(strict_types=1);

namespace SocKit\Operations\Internal\Storage;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;
use SocKit\Configuration\Exceptions\InvalidConfigurationException;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\OperationHandles;
use SocKit\Support\Data\CommandNamespace;

/** Internal owner repositories. A transaction callback must perform local owner SQL only; no remote resolvers. */
#[Internal]
final readonly class OwnerConnection
{
    /** @param array<string, string> $tables */
    public function __construct(private OwnerStorage $storage, private Connection $connection, private OperationHandles $handles, private OperationHandle $handle, private ?CommandNamespace $namespace, private array $tables, private string $prefix) {}

    /** @template T
     * @param Closure(): T $callback
     * @return T */
    public function read(Closure $callback): mixed
    {
        $this->assertRouting();
        if ($this->storage->runner === null) {
            return $callback();
        }
        if ($this->connection->transactionLevel() !== 0) {
            // Lifecycle sampling also runs inside the existing receipt transaction.
            $this->requireTransaction();

            return $callback();
        }

        return $this->storage->run($this->connection, $this->handle, $this->namespace, false, $callback);
    }

    /** @template T
     * @param Closure(self): T $callback
     * @return T */
    public function transaction(Closure $callback): mixed
    {
        if ($this->connection->transactionLevel() !== 0) {
            throw new InvalidConfigurationException(message: 'An operation requires its own owner transaction', detail: ['panel' => $this->handle->surface->panel->value, 'key' => 'transaction']);
        }
        $this->assertRouting();
        if ($this->storage->runner !== null) {
            return $this->storage->run($this->connection, $this->handle, $this->namespace, true, fn () => $callback($this));
        }
        $this->handles->assertCurrent(handle: $this->handle, namespace: $this->namespace);

        $this->connection->beginTransaction();
        try {
            $result = $callback($this);
            $this->connection->commit();

            return $result;
        } catch (\Throwable $error) {
            // Includes a fault immediately before PDO commit. Never touch a caller's outer tx.
            if ($this->connection->transactionLevel() > 0) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    /** Known logical entities only. Policy/receipt/CAS orchestration is added by its owning P2 items. */
    public function table(string $entity): Builder
    {
        $this->assertRouting();
        $this->storage->assertLocal($this->handle, $this->connection);
        if (! isset($this->tables[$entity])) {
            throw new InvalidConfigurationException(message: 'Unknown kernel entity', detail: ['panel' => $this->handle->surface->panel->value, 'key' => 'tables.'.$entity]);
        }
        if ($this->connection->transactionLevel() === 0) {
            $this->handles->assertCurrent(handle: $this->handle, namespace: $this->namespace);
        }

        return $this->connection->table($this->tables[$entity]);
    }

    private function assertRouting(): void
    {
        if ($this->connection->getTablePrefix() !== $this->prefix) {
            throw new InvalidConfigurationException(message: 'Owner connection prefix changed after binding', detail: ['panel' => $this->handle->surface->panel->value, 'key' => 'connection.prefix']);
        }
    }

    /** A wakeup attached to this owner commit; durable delivery belongs to P2.6. */
    public function afterCommit(Closure $callback): void
    {
        if ($this->connection->transactionLevel() === 0) {
            throw new InvalidConfigurationException(message: 'Owner afterCommit requires an active transaction', detail: ['panel' => $this->handle->surface->panel->value, 'key' => 'transaction']);
        }
        $this->connection->afterCommit($callback);
    }

    /** Internal repositories share this exact handle; they cannot supply a second panel/actor identity. */
    public function handle(): OperationHandle
    {
        return $this->handle;
    }

    /** Local guard only: trusted context was checked before BEGIN, no host callbacks under locks. */
    public function requireTransaction(): void
    {
        $this->assertRouting();
        $this->storage->assertLocal($this->handle, $this->connection, write: true);
        if ($this->connection->transactionLevel() !== 1) {
            throw new InvalidConfigurationException(message: 'Surface storage requires its own active owner transaction', detail: ['key' => 'transaction']);
        }
    }
}
