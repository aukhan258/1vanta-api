<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'description', 'configuration', 'is_active', 'is_default'])]
class HeaderTemplate extends Model
{
    protected function casts(): array
    {
        return [
            'configuration' => 'array',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
        ];
    }
}
