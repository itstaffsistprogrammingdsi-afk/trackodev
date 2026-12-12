<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use App\Services\ReferenceCodeService;

class Form extends Model
{
    use HasUuids;

    protected $with = ['fields'];

    protected $table = 'forms';

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'workspace_id',
        'division_id',
        'name',
        'code',
        'slug',
        'description',
        'header_image',
        'theme_color',
        'show_note',
        'note_content',
        'created_by',
        'is_active',
    ];

    protected $casts = [
        'show_note' => 'boolean',
        'is_active' => 'boolean',
        'due_date' => 'datetime'
    ];

    protected static function booted(): void
    {
        static::creating(function (self $form): void {
            if (blank($form->code)) {
                $form->code = app(ReferenceCodeService::class)
                    ->formCode((string) $form->name);
            }
        });
    }

    /*
    |--------------------------------------------------------------------------
    | RELATIONS
    |--------------------------------------------------------------------------
    */

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function fields()
    {
        return $this->hasMany(FormField::class, 'form_id')
            ->orderBy('order');
    }

    public function submissions()
    {
        return $this->hasMany(FormSubmission::class, 'form_id');
    }

public function workspace()
{
    return $this->belongsTo(Workspace::class, 'workspace_id');
}

public function division()
{
    return $this->belongsTo(Division::class, 'division_id');
}
}