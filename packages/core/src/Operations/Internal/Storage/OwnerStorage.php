<?php

declare(strict_types=1);

namespace SocKit\Operations\Internal\Storage;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;
use SocKit\Configuration\Exceptions\InvalidConfigurationException;
use SocKit\Operations\Contracts\OwnerTransactionRunner;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\Data\ReceiptSnapshot;
use SocKit\Operations\Internal\Outbox\OutboxLease;
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Panels\PanelStorage;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Support\Data\InstallationRef;
use SocKit\Support\Data\PayloadDigest;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Data\Revision;
use SocKit\Surfaces\Data\Incarnation;
use SocKit\Surfaces\Data\SurfaceInstance;
use SocKit\Surfaces\Data\SurfaceKindId;
use SocKit\Surfaces\Data\SurfaceRef;

/** Runtime routing only: no schema discovery, DDL, default connection or global configuration mutation. */
#[Internal]
final class OwnerStorage
{
    private bool $running = false;

    private ?Connection $active = null;

    private ?\PDO $pdo = null;

    private ?OperationHandle $current = null;

    private bool $writing = false;

    public function __construct(private readonly ConnectionResolverInterface $connections, private readonly OperationHandles $handles, public readonly ?OwnerTransactionRunner $runner = null) {}

    /** @template T
     * @param Closure(): T $callback
     * @return T */
    public function run(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, bool $write, Closure $callback): mixed
    {
        $runner = $this->runner ?? throw new InvalidConfigurationException('Missing owner runner');
        if ($this->running || $connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new InvalidConfigurationException('Owner callbacks require an idle connection');
        }
        $this->handles->assertCurrent($handle, $namespace);
        $pdo = $connection->getPdo();
        $called = false;
        $completed = null;
        $work = function (?Connection $db = null) use ($connection, $handle, $pdo, $write, $callback, &$called, &$completed): mixed {
            if ($called || ($db !== null && $db !== $connection)) {
                throw new InvalidConfigurationException('Owner work must run once on its selected connection');
            }
            $called = true;
            $this->active = $connection;
            $this->current = $handle;
            $this->pdo = $pdo;
            $this->writing = $write;
            try {
                $this->assertLocal($handle, $connection);
                if ($write && $connection->scalar('SHOW transaction_isolation', useReadPdo: false) !== 'read committed') {
                    throw new InvalidConfigurationException('Owner writes require READ COMMITTED');
                }
                $value = $callback();
                $this->assertLocal($handle, $connection);
                $this->assertEager($value);
                $completed = [$value];

                return $value;
            } finally {
                $this->active = $this->current = $this->pdo = null;
                $this->writing = false;
            }
        };
        $this->running = true;
        try {
            $result = $write ? $runner->transaction($connection, $handle, $namespace, $work) : $runner->read($connection, $handle, $namespace, $work);
            if ($completed === null || $result !== $completed[0] || $connection->transactionLevel() !== 0 || $connection->getRawPdo() !== $pdo || $pdo->inTransaction()) {
                throw new InvalidConfigurationException('Owner runner did not complete its callback and transaction');
            }

            return $completed[0];
        } finally {
            $called = true; // Expire a callback even if the runner returned without invoking it.
            try {
                $this->restoreIdle($connection, $pdo);
            } finally {
                $this->running = false;
            }
        }
    }

    private function restoreIdle(Connection $connection, \PDO $original): void
    {
        try {
            try {
                // Laravel tracks only transactions opened after setPdo. A foreign raw
                // transaction at level zero belongs to someone else.
                if ($connection->transactionLevel() > 0) {
                    $current = $connection->getRawPdo();
                    $connection->rollBack(0);
                    if (! $current instanceof \PDO || $current->inTransaction()) {
                        throw new InvalidConfigurationException('Owner rollback left a busy connection');
                    }
                }
            } finally {
                // A swap resets the Laravel depth without closing the original transaction.
                if ($original->inTransaction()) {
                    $original->rollBack();
                }
            }
            if ($connection->getRawPdo() !== $original) {
                $connection->setPdo($original);
            }
            if ($connection->transactionLevel() !== 0 || $connection->getRawPdo() !== $original || $original->inTransaction()) {
                throw new InvalidConfigurationException('Owner connection is not idle');
            }
        } catch (\Throwable $error) {
            $connection->disconnect();
            throw new InvalidConfigurationException(message: 'Cannot restore owner connection', previous: $error);
        }
    }

    /** Verify local composition without resolving the actor or any remote provider under locks. */
    public function assertLocal(OperationHandle $handle, ConnectionInterface $connection, bool $write = false): void
    {
        if ($this->runner === null) {
            return;
        }
        if ($this->active !== $connection || $this->current === null || $this->current->panel != $handle->panel || $this->current->actor != $handle->actor
            || $this->connections->connection($handle->panel->storage->connection) !== $connection
            || $connection->transactionLevel() !== 1 || $this->active->getRawPdo() !== $this->pdo || ! $this->pdo?->inTransaction()
            || ($write && ! $this->writing)) {
            throw new InvalidConfigurationException('SQL requires its active owner callback and write PDO');
        }
    }

    /** @param array<int, true> $ancestors */
    private function assertEager(mixed $value, array $ancestors = [], int $depth = 0): void
    {
        if ($value === null || is_scalar($value) || $value instanceof \UnitEnum) {
            return;
        }
        if ($depth >= 64) {
            throw new InvalidConfigurationException('Owner result nesting exceeds the limit');
        }
        if (is_object($value)) {
            // Only concrete row and snapshot types may cross the transaction boundary.
            // Inspect physical fields (including private ones) without invoking accessors.
            $id = spl_object_id($value);
            if (isset($ancestors[$id]) || ! in_array($value::class, [
                \stdClass::class, \DateTimeImmutable::class, ReceiptSnapshot::class, OutboxLease::class,
                SurfaceInstance::class, SurfaceRef::class, SurfaceKindId::class, Incarnation::class,
                ActorRef::class, CommandNamespace::class, HostEntityRef::class, InstallationRef::class,
                PanelId::class, PayloadDigest::class, ResourceRef::class, Revision::class,
            ], true) || new \ReflectionClass($value)->isUninitializedLazyObject($value)) {
                throw new InvalidConfigurationException('Owner callbacks must materialize results');
            }
            $ancestors[$id] = true;
            $value = get_mangled_object_vars($value);
        }
        if (! is_array($value)) {
            throw new InvalidConfigurationException('Owner callbacks must materialize results');
        }
        foreach ($value as $key => $item) {
            if (\ReflectionReference::fromArrayElement($value, $key) !== null) {
                throw new InvalidConfigurationException('Owner results cannot contain references');
            }
            $this->assertEager($item, $ancestors, $depth + 1);
        }
    }

    public function forHandle(OperationHandle $handle, ?CommandNamespace $namespace = null): OwnerConnection
    {
        if ($this->running) {
            throw new InvalidConfigurationException('Cannot resolve a second owner within a callback');
        }
        $this->handles->assertCurrent(handle: $handle, namespace: $namespace);

        return $this->bind($handle, $namespace);
    }

    /** Local composition only. The kernel caller verifies frozen definitions and captured
     * actor/binding equality; never resolve ambient actors or host authority under locks. */
    public function forLocalHandle(OperationHandle $handle): OwnerConnection
    {
        $owner = $this->bind($handle, null);
        $owner->requireTransaction();

        return $owner;
    }

    private function bind(OperationHandle $handle, ?CommandNamespace $namespace): OwnerConnection
    {
        $storage = $handle->panel->storage;
        try {
            $connection = $this->connections->connection($storage->connection);
        } catch (\InvalidArgumentException $error) {
            throw new InvalidConfigurationException(message: 'Panel connection is unavailable', detail: ['panel' => $handle->surface->panel->value, 'key' => 'connection'], previous: $error);
        }
        if (! $connection instanceof Connection) {
            throw new InvalidConfigurationException(message: 'Unsupported owner connection implementation', detail: ['panel' => $handle->surface->panel->value, 'key' => 'connection']);
        }
        $prefix = $connection->getTablePrefix();
        $tables = [];
        foreach (PanelStorage::KERNEL_ENTITIES as $entity) {
            $table = $storage->tables[$entity];
            if (! self::identifier($prefix.$table) || ($prefix !== '' && ! self::identifier($prefix)) || ($storage->schema !== null && ! self::identifier($storage->schema))) {
                throw new InvalidConfigurationException(message: 'Invalid final SQL identifier', detail: ['panel' => $handle->surface->panel->value, 'key' => 'tables.'.$entity]);
            }
            // Laravel's grammar applies the driver prefix exactly once to the table segment, never to the schema.
            $tables[$entity] = ($storage->schema === null ? '' : $storage->schema.'.').$table;
        }

        return new OwnerConnection(storage: $this, connection: $connection, handles: $this->handles, handle: $handle, namespace: $namespace, tables: $tables, prefix: $prefix);
    }

    private static function identifier(string $value): bool
    {
        return strlen($value) <= 63 && preg_match('/^[a-z_][a-z0-9_]*$/D', $value) === 1;
    }
}
