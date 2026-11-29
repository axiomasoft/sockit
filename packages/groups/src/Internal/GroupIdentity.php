<?php

declare(strict_types=1);

namespace SocKit\Groups\Internal;

use Packman\Attributes\Internal;
use SocKit\Support\Data\InstallationRef;
use SocKit\Support\Exceptions\InvalidPayloadException;
use SocKit\Surfaces\Data\SurfaceRef;

/** One group per management surface incarnation. Identity does not grant admission. */
#[Internal]
final readonly class GroupIdentity
{
    /** @var array<string, string|int> */
    private array $columnMap;

    private string $digestValue;

    public function __construct(InstallationRef $installation, SurfaceRef $surface)
    {
        $columns = ['installation' => $installation->id, 'panel' => $surface->panel->value,
            'surface_kind' => $surface->kind->value, 'host_type' => $surface->host->type,
            'host_key' => $surface->host->value, 'surface_incarnation' => $surface->incarnation->value];
        $this->columnMap = $columns;
        $this->digestValue = hash('sha256', json_encode($columns, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, string|int> */
    public function columns(): array
    {
        return $this->columnMap;
    }

    public function digest(): string
    {
        return $this->digestValue;
    }

    /** Required after digest lookup or unique-conflict recovery, before disclosing or mutating state.
     * @param array<string, mixed> $row */
    public function verify(array $row): void
    {
        foreach ($this->columns() as $key => $value) {
            if (! array_key_exists($key, $row) || $row[$key] !== $value) {
                throw new InvalidPayloadException('Group identity digest collision or corrupt row');
            }
        }
        if (($row['surface_digest'] ?? null) !== $this->digest()) {
            throw new InvalidPayloadException('Group identity digest mismatch');
        }
    }
}
