<?php

namespace App\Rules\Media;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A path on the temporary upload disk must stay inside it: the disk's URL is built by appending the
 * path, so `..` would reach another container.
 */
class TemporaryUploadPath implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match('#(^|/|\\\\|%2f|%5c)(\.|%2e){2}($|/|\\\\|%2f|%5c)#i', $value) === 1) {
            $fail('The :attribute is not a valid upload path.');
        }
    }
}
