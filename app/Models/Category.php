<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Category extends Model
{
    use HasFactory, HasPublicId, SoftDeletes;

    protected $table = 'menu_categories';

    protected $fillable = ['name'];

    protected function casts(): array
    {
        return [];
    }

    public function menus(): HasMany
    {
        return $this->hasMany(Menu::class);
    }
}
