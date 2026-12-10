<?php

namespace App\Support\Recovery;

use App\Exceptions\RecoveryException;

/**
 * DR-Q3: Explicit checkpointed old_id -> new_id mapping registry for safe replay
 * when an original primary key is already occupied.
 *
 * Never permits overwriting an existing mapping with a conflicting target ID.
 */
final class IdRemapRegistry
{
    /**
     * @var array<string, array<int, int>>
     */
    private array $maps = [];

    /**
     * @param  array<string, array<int|string, int|string>>  $initial
     */
    public function __construct(array $initial = [])
    {
        foreach ($initial as $entity => $entries) {
            if (! is_array($entries)) {
                continue;
            }
            $entityKey = (string) $entity;
            $this->maps[$entityKey] = [];
            foreach ($entries as $oldId => $newId) {
                $this->maps[$entityKey][(int) $oldId] = (int) $newId;
            }
            ksort($this->maps[$entityKey], SORT_NUMERIC);
        }
        ksort($this->maps);
    }

    public function record(string $entity, int $oldId, int $newId): void
    {
        if (isset($this->maps[$entity][$oldId]) && $this->maps[$entity][$oldId] !== $newId) {
            throw RecoveryException::idRemapConflict($entity, $oldId, $this->maps[$entity][$oldId], $newId);
        }

        $this->maps[$entity][$oldId] = $newId;
        ksort($this->maps[$entity], SORT_NUMERIC);
        ksort($this->maps);
    }

    public function resolve(string $entity, int $oldId): int
    {
        return $this->maps[$entity][$oldId] ?? $oldId;
    }

    public function has(string $entity, int $oldId): bool
    {
        return array_key_exists($oldId, $this->maps[$entity] ?? []);
    }

    public function wasRemapped(string $entity, int $oldId): bool
    {
        return isset($this->maps[$entity][$oldId]) && $this->maps[$entity][$oldId] !== $oldId;
    }

    /**
     * @return array<string, array<int, int>>
     */
    public function remappedOnly(): array
    {
        $remapped = [];
        foreach ($this->maps as $entity => $entries) {
            foreach ($entries as $oldId => $newId) {
                if ($oldId !== $newId) {
                    $remapped[$entity][$oldId] = $newId;
                }
            }
        }

        return $remapped;
    }

    /**
     * @return array<string, array<string, int>>
     */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->maps as $entity => $entries) {
            $out[$entity] = [];
            foreach ($entries as $oldId => $newId) {
                $out[$entity][(string) $oldId] = $newId;
            }
        }

        return $out;
    }

    /**
     * Recursively remap entity primary-key references inside a decoded JSON array strictly according to
     * an explicit declarative schema (F-P5-09).
     *
     * Supported schema value formats per key:
     * - `'entity_table'` (string): remap strictly positive `int` values via `resolve($entityTable, $val)`.
     * - `['type' => 'polymorphic', 'type_field' => 'source_type']`: resolve target table via
     *   `TenantTableTopology::morphClassToTable($payload[$typeField])` and remap strictly positive `int`.
     * - `['type' => 'object', 'schema' => array]`: recursively remap nested JSON object (associative array).
     * - `['type' => 'list', 'item_schema' => array]`: recursively remap each object element of a JSON array.
     * - `['type' => 'id_list', 'entity' => 'entity_table']`: remap each strictly positive `int` element of a list.
     *
     * Safety guarantees:
     * - NEVER modifies keys absent from `$schema`.
     * - NEVER rewrites strings, floats, booleans, nulls, or arbitrary numeric quantities/counts/codes.
     * - Preserves all unknown keys, ordering, and non-matching structures unchanged.
     *
     * @param  array<string|int, mixed>  $payload
     * @param  array<string, string|array<string, mixed>>  $schema
     * @return array<string|int, mixed>
     */
    public function remapJsonStructure(array $payload, array $schema): array
    {
        if ($schema === [] || $payload === []) {
            return $payload;
        }

        foreach ($schema as $key => $spec) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }

            $value = $payload[$key];

            if (is_string($spec)) {
                if (is_int($value) && $value > 0) {
                    $payload[$key] = $this->resolve($spec, $value);
                }

                continue;
            }

            if (! is_array($spec) || ! isset($spec['type'])) {
                continue;
            }

            $specType = (string) $spec['type'];

            if ($specType === 'polymorphic') {
                $typeField = (string) ($spec['type_field'] ?? '');
                if (
                    $typeField !== ''
                    && is_int($value)
                    && $value > 0
                    && isset($payload[$typeField])
                    && is_string($payload[$typeField])
                ) {
                    $targetTable = TenantTableTopology::morphClassToTable($payload[$typeField]);
                    if ($targetTable !== null) {
                        $payload[$key] = $this->resolve($targetTable, $value);
                    }
                }

                continue;
            }

            if ($specType === 'object') {
                $nestedSchema = is_array($spec['schema'] ?? null) ? $spec['schema'] : [];
                if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                    $payload[$key] = $this->remapJsonStructure($value, $nestedSchema);
                }

                continue;
            }

            if ($specType === 'list') {
                $itemSchema = is_array($spec['item_schema'] ?? null) ? $spec['item_schema'] : [];
                if (is_array($value) && $value !== []) {
                    foreach ($value as $idx => $element) {
                        if (is_array($element) && $element !== [] && ! array_is_list($element)) {
                            $value[$idx] = $this->remapJsonStructure($element, $itemSchema);
                        }
                    }
                    $payload[$key] = $value;
                }

                continue;
            }

            if ($specType === 'id_list') {
                $entity = is_string($spec['entity'] ?? null) ? $spec['entity'] : '';
                if ($entity !== '' && is_array($value) && $value !== []) {
                    foreach ($value as $idx => $element) {
                        if (is_int($element) && $element > 0) {
                            $value[$idx] = $this->resolve($entity, $element);
                        }
                    }
                    $payload[$key] = $value;
                }
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $checkpoint
     */
    public static function fromCheckpoint(array $checkpoint): self
    {
        $raw = $checkpoint['id_map'] ?? [];

        return new self(is_array($raw) ? $raw : []);
    }
}
