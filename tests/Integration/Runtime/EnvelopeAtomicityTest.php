<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use SocKit\Configuration\Exceptions\InvalidConfigurationException;
use SocKit\Errors\Enums\ProblemCode;
use SocKit\Operations\Contracts\OwnerTransactionRunner;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\Internal\Storage\OwnerStorage;
use SocKit\Operations\OperationHandles;
use SocKit\Support\CanonicalJson;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\Revision;
use SocKit\Tests\Fixtures\Runtime\EnvelopeScenario;

it('commits one state revision receipt and outbox and replays only original references', function (): void {
    $s = new EnvelopeScenario;
    try {
        $first = $s->execute();
        expect($first->isSuccess())->toBeTrue();
        $connection = $s->base->db->capsule->getConnection('owner_a');
        $guard = $connection->table('panel_a.a_receipts')->value('guard_context');
        $context = is_string($guard) ? json_decode($guard, true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($context)) {
            throw new RuntimeException('Expected receipt guard context');
        }
        expect(array_key_exists('resource', $context))->toBeFalse();
        $second = $s->execute();
        $connection->table('panel_a.a_receipts')->update(['guard_context' => CanonicalJson::encode([...$context, 'resource' => null])]);
        expect($s->execute()->toWire())->toBe($first->toWire());
        $lookup = $s->operations->lookup(handle: $s->handle, namespace: $s->command()->namespace, key: $s->command()->key);
        expect($second->toWire())->toBe($first->toWire())->and($lookup?->toWire())->toBe($first->toWire())
            ->and($s->mutation->writes)->toBe(1)->and($s->counts())->toBe(['effects' => 1, 'revision' => 2, 'receipts' => 1, 'outbox' => 1])
            ->and($s->base->consumer->calls)->toBe(0);
    } finally {
        $s->cleanup();
    }
});

it('rolls back every set on a real SQL fault at each persist boundary', function (string $stage): void {
    $s = new EnvelopeScenario;
    try {
        $connection = $s->base->db->capsule->getConnection('owner_a');
        $armed = true;
        $throw = function () use (&$armed): void {
            if ($armed) {
                $armed = false;
                throw new RuntimeException('injected owner fault');
            }
        };
        if ($stage === 'before_commit') {
            ($connection->getEventDispatcher() ?? throw new RuntimeException('Missing event dispatcher'))->listen(TransactionCommitting::class, $throw);
        } else {
            $connection->listen(function (QueryExecuted $q) use ($stage, $throw): void {
                $sql = $q->sql;
                if (($stage === 'state' && str_starts_with($sql, 'update') && str_contains($sql, 'envelope_state'))
                    || ($stage === 'revision' && str_starts_with($sql, 'update') && str_contains($sql, 'envelope_revisions'))
                    || ($stage === 'receipt' && str_starts_with($sql, 'update') && str_contains($sql, '"outcome"'))
                    || ($stage === 'outbox' && str_starts_with($sql, 'INSERT') && str_contains($sql, 'a_outbox'))) {
                    $throw();
                }
            });
        }
        $result = $s->execute();
        expect($result->isSuccess())->toBeFalse()->and($armed)->toBeFalse()->and($s->counts())->toBe(['effects' => 0, 'revision' => 1, 'receipts' => 0, 'outbox' => 0])
            ->and($connection->transactionLevel())->toBe(0)->and($connection->getPdo()->inTransaction())->toBeFalse()->and($s->base->consumer->calls)->toBe(0);
    } finally {
        $s->cleanup();
    }
})->with(['state', 'revision', 'receipt', 'outbox', 'before_commit']);

it('rejects a nested owner transaction without changing or completing the caller transaction', function (): void {
    $s = new EnvelopeScenario;
    try {
        $command = $s->command();
        $connection = $s->base->db->capsule->getConnection('owner_a');
        $connection->beginTransaction();
        try {
            expect($s->execute($command)->problem)->toBe(ProblemCode::ConfigurationInvalid)->and($s->mutation->locks)->toBe(0)->and($s->target->levels)->toBe([])
                ->and($connection->transactionLevel())->toBe(1)->and($connection->getPdo()->inTransaction())->toBeTrue();
        } finally {
            $connection->rollBack();
        }
        expect($s->counts())->toBe(['effects' => 0, 'revision' => 1, 'receipts' => 0, 'outbox' => 0]);
    } finally {
        $s->cleanup();
    }
});

it('rolls back owner protocol violations instead of trusting a successful effect DTO', function (string $bad): void {
    $s = new EnvelopeScenario;
    try {
        $s->mutation->bad = $bad;
        expect($s->execute()->isSuccess())->toBeFalse()->and($s->counts())->toBe(['effects' => 0, 'revision' => 1, 'receipts' => 0, 'outbox' => 0]);
    } finally {
        $s->cleanup();
    }
})->with(['rows', 'revision', 'events', 'generation', 'safety']);

it('rejects invalid runner work and restores the root transaction after failure', function (string $fault): void {
    $s = new EnvelopeScenario;
    try {
        $app = $s->base->app;
        $db = $s->base->db->capsule->getConnection('owner_a');
        $pdo = $db->getPdo();
        $runner = new class($fault, $s->base->db->decoy) implements OwnerTransactionRunner
        {
            public ?Closure $saved = null;

            public function __construct(private readonly string $fault, private readonly PDO $other) {}

            public function read(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $read): mixed
            {
                return $connection->transaction($read);
            }

            public function transaction(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $write): mixed
            {
                $this->saved = $write;
                if ($this->fault === 'skip') {
                    return null;
                }
                $original = $connection->getPdo();
                try {
                    if ($this->fault === 'pdo') {
                        $connection->setPdo($this->other);
                    }

                    return $connection->transaction(function () use ($write, $connection): mixed {
                        if ($this->fault === 'isolation') {
                            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                        }
                        $result = $write();

                        return $this->fault === 'twice' ? $write() : $result;
                    });
                } finally {
                    if ($this->fault === 'pdo') {
                        $connection->setPdo($original);
                    }
                }
            }
        };
        $app->instance(OwnerTransactionRunner::class, $runner);
        $app->forgetInstance(OwnerStorage::class);
        $owner = $s->base->owner();
        $other = $s->base->owner('acme.b');
        $calls = 0;
        $work = function () use (&$calls, $fault, $db, $other, $owner): mixed {
            $calls++;
            $db->table('panel_a.envelope_state')->increment('effects');

            return match ($fault) {
                'throw' => throw new RuntimeException('original owner fault'),
                'lazy' => [$db->table('panel_a.envelope_state')->cursor()],
                'nested' => $owner->transaction(fn () => null),
                'foreign' => $other->transaction(fn () => null),
                default => 1,
            };
        };
        expect(fn () => $owner->transaction($work))->toThrow($fault === 'throw' ? 'original owner fault' : InvalidConfigurationException::class);
        expect($runner->saved)->not->toBeNull();
        expect(fn () => ($runner->saved ?? throw new RuntimeException('Missing work'))())->toThrow(InvalidConfigurationException::class);
        expect($calls)->toBe(in_array($fault, ['pdo', 'skip', 'isolation'], true) ? 0 : 1)
            ->and($db->transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse()
            ->and($s->counts()['effects'])->toBe(0);
    } finally {
        $s->cleanup();
    }
})->with(['skip', 'pdo', 'isolation', 'twice', 'lazy', 'throw', 'nested', 'foreign']);

it('rejects a cursor inside an object before read completion or write commit', function (): void {
    $s = new EnvelopeScenario;
    try {
        $app = $s->base->app;
        $db = $s->base->db->capsule->getConnection('owner_a');
        $app->instance(OwnerTransactionRunner::class, new class implements OwnerTransactionRunner
        {
            public function read(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $read): mixed
            {
                return $connection->transaction($read);
            }

            public function transaction(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $write): mixed
            {
                return $connection->transaction($write);
            }
        });
        $app->forgetInstance(OwnerStorage::class);
        $handles = $app->make(OperationHandles::class);
        $lazy = fn () => (object) ['cursor' => $db->cursor('SELECT 1 AS id')];
        expect(fn () => $handles->readOwner($s->handle, $lazy))->toThrow(InvalidConfigurationException::class);
        $owner = $s->base->owner();
        expect(fn () => $owner->transaction(function () use ($db, $lazy) {
            $db->table('panel_a.envelope_state')->increment('effects');

            return (object) ['nested' => [$lazy()]];
        }))->toThrow(InvalidConfigurationException::class);
        $object = new stdClass;
        $object->self = $object;
        $array = [];
        $array['self'] = &$array;
        $ghost = new ReflectionClass(Revision::class)->newLazyGhost(static fn () => throw new LogicException('Unexpected lazy initialization'));
        foreach ([$object, $array, $ghost, STDERR, $db->getPdo(), $db->table('panel_a.envelope_state'), $lazy, new ArrayObject] as $opaque) {
            expect(fn () => $owner->read(fn () => $opaque))->toThrow(InvalidConfigurationException::class);
        }
        expect($s->counts()['effects'])->toBe(0)
            ->and($db->transactionLevel())->toBe(0)->and($db->getPdo()->inTransaction())->toBeFalse()
            ->and($owner->read(fn () => $db->scalar('SELECT 1')))->toBe(1);
    } finally {
        $s->cleanup();
    }
});

it('recovers the selected connection after a runner swaps PDO without cleanup', function (string $fault): void {
    $s = new EnvelopeScenario;
    $other = $s->base->db->decoy;
    try {
        $app = $s->base->app;
        $db = $s->base->db->capsule->getConnection('owner_a');
        $pdo = $db->getPdo();
        $app->instance(OwnerTransactionRunner::class, new class($other, $fault) implements OwnerTransactionRunner
        {
            private bool $first = true;

            public function __construct(private readonly PDO $other, private readonly string $fault) {}

            public function read(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $read): mixed
            {
                if (! $this->first) {
                    return $connection->transaction($read);
                }
                $this->first = false;
                if ($this->fault === 'both') {
                    $connection->beginTransaction();
                }
                $connection->setPdo($this->other);
                if ($this->fault !== 'foreign') {
                    $connection->beginTransaction();
                }

                return $read();
            }

            public function transaction(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $write): mixed
            {
                throw new LogicException('Unexpected write');
            }
        });
        $app->forgetInstance(OwnerStorage::class);
        $handles = $app->make(OperationHandles::class);
        $read = fn () => $handles->readOwner($s->handle, fn () => $db->scalar('SELECT 1'));
        $pdo->beginTransaction();
        expect($read)->toThrow(InvalidConfigurationException::class);
        expect($pdo->inTransaction())->toBeTrue();
        $pdo->rollBack();
        if ($fault === 'foreign') {
            $other->beginTransaction();
        }
        expect($read)->toThrow(InvalidConfigurationException::class);
        expect($db->transactionLevel())->toBe(0)->and($db->getPdo())->toBe($pdo)
            ->and($pdo->inTransaction())->toBeFalse()->and($other->inTransaction())->toBe($fault === 'foreign')
            ->and($read())->toBe(1)->and($db->getPdo())->toBe($pdo)->and($db->transactionLevel())->toBe(0);
    } finally {
        if ($other->inTransaction()) {
            $other->rollBack();
        }
        $s->cleanup();
    }
})->with(['swapped', 'both', 'foreign']);
