<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['platform', 'payload', 'cookie_count', 'expires_at', 'original_filename'])]
#[Hidden(['payload'])]
class PlatformCookie extends Model
{
    protected function casts(): array
    {
        return [
            'payload' => 'encrypted',
            'expires_at' => 'datetime',
            'cookie_count' => 'integer',
        ];
    }
}
