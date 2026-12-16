<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Project extends Model
{
    use HasFactory;

    protected $hidden = ['brochure_path', 'price_list_path'];

    protected static function booted(): void
    {
        static::deleted(function (Project $project) {
            Storage::disk('local')->delete(array_filter([$project->brochure_path, $project->price_list_path]));
        });
    }

    protected $table = 'projects'; 

    protected $fillable = [
        'name',
        'email',
        'phone',
        'enable',
        'address',
		'inventory',
		'min_price',
		'max_price'
    ];

    protected $casts = [
        'enable' => 'boolean',
    ];
}
