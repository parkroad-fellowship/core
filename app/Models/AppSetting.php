<?php

namespace App\Models;

use App\Enums\PRFFeature;
use App\Enums\PRFIntegration;
use App\Models\Concerns\HasModelPermissions;
use App\Observers\AppSettingObserver;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

#[Fillable([
    'tenant_id',
    'group',
    'key',
    'value',
    'type',
])]
#[ObservedBy(AppSettingObserver::class)]
class AppSetting extends Model
{
    use BelongsToTenant;
    use HasModelPermissions;

    private const CACHE_TTL = 3600;

    public const ENCRYPTED_PREFIX = 'enc:';

    public static function getCacheKey(): string
    {
        $tenantId = tenancy()->initialized ? tenant('id') : 'central';

        return "app_settings_{$tenantId}";
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (!tenancy()->initialized) {
            return $default;
        }

        $tenantId = tenant('id');

        // Cache the stored (still encrypted) values; secrets are only decrypted on read.
        $settings = Cache::remember(self::getCacheKey(), self::CACHE_TTL, function () use ($tenantId): array {
            return self::query()
                ->where('tenant_id', $tenantId)
                ->get()
                ->mapWithKeys(fn(self $setting) => [
                    $setting->key => ['type' => $setting->type, 'value' => $setting->value],
                ])
                ->toArray();
        });

        if (!array_key_exists($key, $settings)) {
            return $default;
        }

        try {
            return self::castStoredValue($settings[$key]['type'], $settings[$key]['value']) ?? $default;
        } catch (DecryptException $exception) {
            self::reportUndecryptable($key, $exception);

            return $default;
        }
    }

    public static function set(string $key, mixed $value, ?string $group = null, string $type = 'string'): self
    {
        if (!tenancy()->initialized) {
            throw new \RuntimeException('Refusing to write AppSetting outside tenant context.');
        }

        $group = $group ?? explode('.', $key)[0] ?? 'general';

        $record = self::updateOrCreate(['tenant_id' => tenant('id'), 'key' => $key], [
            'tenant_id' => tenant('id'),
            'group' => $group,
            'key' => $key,
            'value' => is_scalar($value) ? (string) $value : json_encode($value),
            'type' => $type,
        ]);

        self::clearCache();

        return $record;
    }

    public static function clearCache(): void
    {
        Cache::forget(self::getCacheKey());
    }

    public static function isFeatureEnabled(PRFFeature $feature): bool
    {
        if (in_array($feature, PRFFeature::core(), true)) {
            return true;
        }

        return (bool) self::get("feature.{$feature->value}", false);
    }

    /**
     * The stored value cast to its type. A secret that cannot be decrypted (e.g. after an APP_KEY
     * change) reads as null so the settings page still renders and the value can be re-entered.
     */
    public function castValue(): mixed
    {
        try {
            return self::castStoredValue($this->type, $this->value);
        } catch (DecryptException $exception) {
            self::reportUndecryptable($this->key, $exception);

            return null;
        }
    }

    public function isSecret(): bool
    {
        return PRFIntegration::isSecretSetting($this->key);
    }

    /**
     * Encrypt the value of secret settings before it is written. Idempotent.
     */
    public function encryptSecretValue(): void
    {
        if ($this->isSecret() && filled($this->value) && !str_starts_with($this->value, self::ENCRYPTED_PREFIX)) {
            $this->value = self::ENCRYPTED_PREFIX . Crypt::encryptString($this->value);
        }
    }

    /**
     * Report an undecryptable secret at most once an hour per tenant and key; it is read on every request.
     */
    private static function reportUndecryptable(string $key, DecryptException $exception): void
    {
        if (Cache::add(self::getCacheKey() . "_undecryptable_{$key}", true, self::CACHE_TTL)) {
            report($exception);
        }
    }

    /**
     * Throws DecryptException for an unreadable secret; get() and castValue() treat that as unset.
     */
    public static function castStoredValue(?string $type, ?string $value): mixed
    {
        if ($value !== null && str_starts_with($value, self::ENCRYPTED_PREFIX)) {
            $value = Crypt::decryptString(substr($value, strlen(self::ENCRYPTED_PREFIX)));
        }

        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $value,
            'array' => json_decode($value ?? '', true) ?? [],
            default => $value,
        };
    }
}
