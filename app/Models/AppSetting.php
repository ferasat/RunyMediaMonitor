<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['key', 'value'])]
class AppSetting extends Model
{
    public static function getValue(string $key): ?string
    {
        $value = static::query()->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }

    public static function putValue(string $key, ?string $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public static function forgetKey(string $key): void
    {
        static::query()->where('key', $key)->delete();
    }
}
