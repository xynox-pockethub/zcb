<?php
// app/Models/SystemSetting.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SystemSetting extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'key', 'value', 'type',
        'description', 'group_name', 'updated_by',
    ];

    protected $casts = [
        'updated_at' => 'datetime',
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        $cacheKey = "setting:{$key}";

        try {
            return Cache::remember($cacheKey, 300, function () use ($key, $default) {
                return static::resolveValue($key, $default);
            });
        } catch (\Throwable $e) {
            Log::warning("SystemSetting cache access failed for key '{$key}': " . $e->getMessage());
            return static::resolveValue($key, $default);
        }
    }

    public static function set(string $key, mixed $value): void
    {
        static::where('key', $key)->update(['value' => (string) $value]);

        try {
            Cache::forget("setting:{$key}");
        } catch (\Throwable $e) {
            Log::warning("Failed to clear SystemSetting cache for key '{$key}': " . $e->getMessage());
        }
    }

    private static function resolveValue(string $key, mixed $default): mixed
    {
        $setting = static::where('key', $key)->first();

        if (!$setting) {
            return $default;
        }

        return match ($setting->type) {
            'integer' => (int) $setting->value,
            'decimal' => (float) $setting->value,
            'boolean' => $setting->value === 'true',
            'json'    => json_decode($setting->value, true),
            default   => $setting->value,
        };
    }

    public static function getMany(array $keys): array
    {
        $settings = static::whereIn('key', $keys)->get()->keyBy('key');
        $result   = [];

        foreach ($keys as $key) {
            $setting      = $settings->get($key);
            $result[$key] = $setting
                ? static::castValue($setting->value, $setting->type)
                : null;
        }

        return $result;
    }

    private static function castValue(string $value, string $type): mixed
    {
        return match ($type) {
            'integer' => (int) $value,
            'decimal' => (float) $value,
            'boolean' => $value === 'true',
            'json'    => json_decode($value, true),
            default   => $value,
        };
    }
}