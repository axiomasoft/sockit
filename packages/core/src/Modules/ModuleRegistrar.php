<?php

declare(strict_types=1);

namespace SocKit\Modules;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use SocKit\Configuration\Exceptions\InvalidConfigurationException;
use SocKit\Modules\Contracts\ModuleSettingsSchema;
use SocKit\Modules\Exceptions\InvalidModuleException;
use SocKit\Operations\Contracts\OutboxConsumer;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Schema\Contracts\SchemaContribution;
use SocKit\Support\Enums\ResourceKind;
use SocKit\Surfaces\Contracts\TargetResolver;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ModuleRegistrar
{
    /** @var list<string> */
    private array $features = [];

    /** @var list<string> */
    private array $surfaces = [];

    /** @var class-string<ModuleSettingsSchema>|null */
    private ?string $schema = null;

    /** @var array<string, class-string<TargetResolver>> */
    private array $targets = [];

    /** @var array<string, class-string<OutboxConsumer>> */
    private array $consumers = [];

    /** @var array<string, class-string<OutboxResourceGuard>> */
    private array $outboxGuards = [];

    public function outboxResourceGuard(string $kind, string $guard): self
    {
        $this->mutable();
        if (ResourceKind::tryFrom($kind) === null || ! is_subclass_of($guard, OutboxResourceGuard::class) || ! new \ReflectionClass($guard)->isInstantiable()) {
            $this->fail(key: 'outbox_guards.'.$kind, rule: 'MODULE_OUTBOX_GUARD_INVALID');
        }
        if (isset($this->outboxGuards[$kind])) {
            $this->fail(key: 'outbox_guards.'.$kind, rule: 'MODULE_OUTBOX_GUARD_DUPLICATE');
        }
        $this->outboxGuards[$kind] = $guard;

        return $this;
    }

    /** @return array<string, class-string<OutboxResourceGuard>> */
    public function outboxGuards(): array
    {
        return $this->outboxGuards;
    }

    public function outboxConsumer(string $id, string $consumer): self
    {
        $this->mutable();
        if (preg_match('/^[a-z][a-z0-9_.-]{0,95}$/D', $id) !== 1 || ! is_subclass_of($consumer, OutboxConsumer::class) || ! new \ReflectionClass($consumer)->isInstantiable()) {
            $this->fail(key: 'consumers.'.$id, rule: 'MODULE_CONSUMER_INVALID');
        }
        if (isset($this->consumers[$id])) {
            $this->fail(key: 'consumers.'.$id, rule: 'MODULE_CONSUMER_DUPLICATE');
        }
        $this->consumers[$id] = $consumer;

        return $this;
    }

    /** @var class-string<SchemaContribution>|null */
    private ?string $schemaContribution = null;

    public function schema(string $contribution): self
    {
        $this->mutable();
        if ($this->schemaContribution !== null) {
            $this->fail(key: 'schema', rule: 'MODULE_SCHEMA_DUPLICATE');
        }
        if (! is_subclass_of($contribution, SchemaContribution::class) || ! new \ReflectionClass($contribution)->isInstantiable()) {
            $this->fail(key: 'schema', rule: 'MODULE_SCHEMA_INVALID');
        }
        $this->schemaContribution = $contribution;

        return $this;
    }

    private bool $frozen = false;

    public function freeze(): void
    {
        $this->frozen = true;
    }

    private function mutable(): void
    {
        if ($this->frozen) {
            $this->fail(key: 'registration', rule: 'MODULE_REGISTRATION_CLOSED');
        }
    }

    /** Register an immutable FQCN capability. Instances are resolved only at operation time. */
    public function target(string $alias, string $resolver): self
    {
        $this->mutable();
        if (preg_match('/^[a-z][a-z0-9_.-]{0,95}$/D', $alias) !== 1 || ! is_subclass_of($resolver, TargetResolver::class) || ! new \ReflectionClass($resolver)->isInstantiable()) {
            $this->fail(key: 'targets.'.$alias, rule: 'MODULE_TARGET_INVALID');
        }
        if (isset($this->targets[$alias])) {
            throw new InvalidConfigurationException(message: 'Duplicate target capability', detail: ['module' => $this->module, 'key' => 'targets.'.$alias, 'rule' => 'MODULE_TARGET_DUPLICATE']);
        }
        $this->targets[$alias] = $resolver;

        return $this;
    }

    public function __construct(public readonly string $module) {}

    public function settings(string $schema): self
    {
        if ($this->schema !== null) {
            $this->fail(key: 'settings', rule: 'MODULE_SETTINGS_SCHEMA_DUPLICATE');
        }
        if (! is_subclass_of($schema, ModuleSettingsSchema::class) || ! new \ReflectionClass($schema)->isInstantiable()) {
            $this->fail(key: 'settings', rule: 'MODULE_SETTINGS_SCHEMA_INVALID');
        }
        $this->schema = $schema;

        return $this;
    }

    public function feature(string $feature): self
    {
        if (preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $feature) !== 1) {
            $this->fail(key: 'features', rule: 'MODULE_FEATURE_INVALID');
        }
        $this->features[] = $feature;

        return $this;
    }

    public function surface(string $provider): self
    {
        $this->surfaces[] = $provider;

        return $this;
    }

    /** @return array{surfaces:list<string>, features:list<string>, settings:class-string<ModuleSettingsSchema>|null, schema:class-string<SchemaContribution>|null, targets:array<string, class-string<TargetResolver>>, consumers:array<string, class-string<OutboxConsumer>>} */
    public function declarations(): array
    {
        return ['surfaces' => $this->surfaces, 'features' => $this->features, 'settings' => $this->schema, 'schema' => $this->schemaContribution, 'targets' => $this->targets, 'consumers' => $this->consumers];
    }

    private function fail(string $key, string $rule): never
    {
        throw new InvalidModuleException([['module' => $this->module, 'key' => $key, 'rule' => $rule]]);
    }
}
