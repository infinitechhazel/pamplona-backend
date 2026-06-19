<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportFile extends Model
{
    use HasFactory;

    protected $fillable = [
        'report_id',
        'name',
        'path',
        'type',
        'size',
    ];

    // Add 'url' to the appends array so it's included in JSON responses
    protected $appends = ['url'];

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    public function getUrlAttribute(): string
    {
        // If path already starts with http/https, return as is
        if (str_starts_with($this->path, 'http://') || str_starts_with($this->path, 'https://')) {
            return $this->path;
        }

        // Return the full storage URL
        // This assumes your files are stored in storage/app/public
        // and you've run php artisan storage:link
        return asset('storage/' . $this->path);
    }
}