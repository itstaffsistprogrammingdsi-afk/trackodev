<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class CardAttachment extends Model
{
    use HasUuids;

    protected $fillable = [
        'card_id', 'replaces_attachment_id', 'version',
        'archived_at', 'archived_by', 'uploaded_by', 'file_name',
        'file_path', 'file_type', 'file_size',
        'link_url', 'attachment_type', 'quantity',
        'result_description', 'qc_quantity', 'qc_note',
        'qc_by', 'qc_at',

    ];

    protected $casts = [
    'quantity' => 'integer',
    'result_description' => 'string',
    'qc_quantity' => 'integer',
    'qc_at' => 'datetime',
    'archived_at' => 'datetime',
    ];
    
    protected $appends = [
        'file_url'
    ];

    public function getFileUrlAttribute(): ?string
    {
        if (!$this->file_path) {
            return null;
        }

        return Storage::disk('public')->url($this->file_path);
    }

    public function isPdf(): bool
    {
        return str_contains(strtolower((string) $this->file_type), 'pdf')
            || str_ends_with(strtolower((string) $this->file_name), '.pdf');
    }

    public function isDownloadLocked(?User $user = null): bool
    {
        // Super Admin boleh membuka arsip PDF lama untuk kebutuhan audit.
        if ($user?->isSuperAdmin()) {
            return false;
        }

        return $this->isPdf()
            && $this->created_at !== null
            && $this->created_at->lt(now()->subMonth());
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function replacedAttachment(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_attachment_id');
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_attachment_id');
    }

    public function archiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function qcBy()
{
    return $this->belongsTo(User::class, 'qc_by');
}
}
