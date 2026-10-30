<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $table = 'app_settings';

    protected $fillable = ['key', 'value'];

    public static function get(string $key, $default = null): ?string
    {
        return Cache::remember("setting_{$key}", 3600, function () use ($key, $default) {
            return static::where('key', $key)->value('value') ?? $default;
        });
    }

    public static function set(string $key, mixed $value): void
    {
        // Normalkan: kolom DB NOT NULL, jadi null → string kosong
        if ($value === null) {
            $value = '';
        }

        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        } elseif (! is_string($value)) {
            $value = (string) $value;
        }

        static::updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );
        Cache::forget("setting_{$key}");
    }
}
