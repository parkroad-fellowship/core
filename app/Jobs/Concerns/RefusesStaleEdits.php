<?php

namespace App\Jobs\Concerns;

use App\Exceptions\StaleEdit;

trait RefusesStaleEdits
{
    /**
     * `base` is what each field held when the person began their edit. A field being written that
     * no longer holds it was changed by someone else, unless it already holds what is being written.
     * `own` lists, by field, what the person's earlier edits wrote that this one was made on top of:
     * one may have landed since, which is not someone else's change.
     *
     * Values are compared rather than `updated_at`, which a write of the person's own (an item
     * added, an earlier edit sent) would also move.
     *
     * @param  array<string, mixed>  $data  The validated request, with `base` and `own`.
     * @param  array<string, mixed>  $current  What the record holds now, named as the request names it.
     *
     * @throws StaleEdit
     */
    protected function refuseStaleEdit(array $data, array $current): void
    {
        foreach ($data['base'] ?? [] as $field => $seen) {
            $now = (string) ($current[$field] ?? '');

            if ($now === (string) ($seen ?? '')) {
                continue;
            }

            foreach ($data['own'][$field] ?? [] as $written) {
                if ($now === (string) ($written ?? '')) {
                    continue 2;
                }
            }

            throw_unless(array_key_exists($field, $data) && $now === (string) ($data[$field] ?? ''), StaleEdit::class);
        }
    }
}
