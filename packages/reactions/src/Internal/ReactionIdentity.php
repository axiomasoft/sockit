<?php

declare(strict_types=1);

namespace SocKit\Reactions\Internal;

use Packman\Attributes\Internal;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Data\InstallationRef;
use SocKit\Support\Exceptions\InvalidPayloadException;
use SocKit\Surfaces\Data\SurfaceRef;
use SocKit\Surfaces\Data\TargetRef;

/** Persistence identity only, never authorization. Every digest lookup must verify the full row. */
#[Internal]
final readonly class ReactionIdentity
{
    /** @var array<string, string|int> */
    private array $columnMap;

    private string $digestValue;

    public function __construct(InstallationRef $installation, SurfaceRef $surface, TargetRef $target, string $kind, private ?ActorRef $actor = null)
    {
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $kind) !== 1) {
            throw new InvalidPayloadException('Invalid reaction kind');
        }
        $columns = ['installation' => $installation->id, 'panel' => $surface->panel->value,
            'surface_kind' => $surface->kind->value, 'host_type' => $surface->host->type, 'host_key' => $surface->host->value,
            'surface_incarnation' => $surface->incarnation->value, 'target_type' => $target->host->type,
            'target_key' => $target->host->value, 'target_incarnation' => $target->incarnation->value, 'reaction_kind' => $kind];
        if ($actor !== null) {
            $columns['actor_ref'] = $actor->toWire();
        }
        $this->columnMap = $columns;
        $this->digestValue = hash('sha256', json_encode($columns, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Count identity omits actor; membership identity requires it.
     * @return array<string, string|int> */
    public function columns(): array
    {
        return $this->columnMap;
    }

    public function digest(): string
    {
        return $this->digestValue;
    }

    /** Use after SELECT (including unique-conflict recovery), before reading/updating an existing row.
     * @param array<string, mixed> $row */
    public function verify(array $row): void
    {
        foreach ($this->columns() as $key => $value) {
            if (! array_key_exists($key, $row) || $row[$key] !== $value) {
                throw new InvalidPayloadException('Reaction identity digest collision or corrupt row');
            }
        }
        if (($row['identity_digest'] ?? null) !== $this->digest() || array_key_exists('actor_ref', $row) !== ($this->actor !== null)) {
            throw new InvalidPayloadException('Reaction identity digest mismatch');
        }
    }
}
