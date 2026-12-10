<?php

namespace App\Http\Requests\Inventory\Concerns;

trait NormalizesInventoryInputs
{
    /**
     * Uppercase and trim code identifiers cleanly so validation and idempotency hashing stay deterministic.
     *
     * @param  array<int, string>  $codeFields
     */
    protected function normalizeInventoryFields(array $codeFields, bool $normalizeItems = false): void
    {
        $updates = [];

        foreach ($codeFields as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $updates[$field] = strtoupper(trim($value));
            }
        }

        if ($normalizeItems && is_array($this->input('items'))) {
            $items = $this->input('items');
            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (isset($item['code']) && is_string($item['code'])) {
                    $items[$index]['code'] = strtoupper(trim($item['code']));
                }
                if (isset($item['name']) && is_string($item['name'])) {
                    $items[$index]['name'] = trim($item['name']);
                }
            }
            $updates['items'] = $items;
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }
}
