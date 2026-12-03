<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Auth\User as Authenticatable;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Notifications\Notifiable;

use Laravel\Sanctum\HasApiTokens;

use Spatie\Permission\Traits\HasRoles;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class User extends Authenticatable
{
    use HasFactory,
        Notifiable,
        HasUuids,
        HasApiTokens,
        HasRoles;

    // ============================================
    // ROLE CONSTANTS
    // ============================================

    public const ROLE_SUPER_ADMIN = 'super_admin';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_MANAGER = 'manager';

    public const ROLE_SPV = 'spv';

    public const ROLE_KOORDINATOR = 'koordinator';

    public const ROLE_HRD = 'hrd';

    public const ROLE_USER = 'user';

    // ============================================
    // SPATIE GUARD
    // ============================================

    protected string $guard_name = 'web';

    // ============================================
    // FILLABLE
    // ============================================

    protected $fillable = [
        'name',
        'email',
        'password',
        'avatar',
        'phone',
        'hris_id',
        'hris_updated_at',
    ];

    // ============================================
    // HIDDEN
    // ============================================

    protected $hidden = [
        'password',
        'remember_token',
    ];

    // ============================================
    // CASTS
    // ============================================

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'hris_id' => 'integer',
            'hris_updated_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    // ============================================
    // PRESENCE
    // ============================================

    /**
     * Tandai user sedang aktif tanpa mengubah updated_at profilnya.
     */
    public function markPresence(?CarbonInterface $seenAt = null): void
    {
        $timestamps = $this->timestamps;
        $this->timestamps = false;

        try {
            $this->forceFill([
                'last_seen_at' => $seenAt ?? now(),
            ])->saveQuietly();
        } finally {
            $this->timestamps = $timestamps;
        }
    }

    /**
     * Hapus status online saat user logout.
     */
    public function clearPresence(): void
    {
        $timestamps = $this->timestamps;
        $this->timestamps = false;

        try {
            $this->forceFill([
                'last_seen_at' => null,
            ])->saveQuietly();
        } finally {
            $this->timestamps = $timestamps;
        }
    }

    // ============================================
    // ROLE HELPERS
    // ============================================

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(
            self::ROLE_SUPER_ADMIN
        );
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(
            self::ROLE_ADMIN
        );
    }

    public function isManager(): bool
    {
        return $this->hasRole(
            self::ROLE_MANAGER
        );
    }

    public function isSpv(): bool
    {
        return $this->hasRole(
            self::ROLE_SPV
        );
    }

    public function isKoordinator(): bool
    {
        return $this->hasRole(
            self::ROLE_KOORDINATOR
        );
    }

    /**
     * Otoritas penuh atas divisi: Manager & SPV.
     *
     * Dipakai untuk aksi yang memang butuh kewenangan penuh (kelola
     * division/workspace, bypass, dan operasi tulis lintas fungsi).
     * Admin & Koordinator tetap punya scope divisi, tetapi CRUD-nya
     * dibatasi lewat permission.
     */
    public function managesDivision(): bool
    {
        return $this->isManager() || $this->isSpv();
    }

    /**
     * Scope data tingkat divisi untuk Manager, SPV, Admin, dan Koordinator.
     *
     * Dipakai untuk visibilitas baca (campaign, form, report, ranking,
     * mirror) supaya keempat role bisa melihat data satu divisinya tanpa
     * otomatis mendapat akses tulis penuh.
     */
    public function hasDivisionScope(): bool
    {
        return $this->hasAnyRole([
            self::ROLE_MANAGER,
            self::ROLE_SPV,
            self::ROLE_ADMIN,
            self::ROLE_KOORDINATOR,
        ]) || $this->divisions()
            ->wherePivot('role', 'admin')
            ->exists();
    }

    /**
     * Admin division dapat didefinisikan oleh role sistem maupun role pada
     * pivot division_user (data produksi lama memakai keduanya).
     */
    public function isDivisionAdmin(): bool
    {
        return $this->hasDivisionScope();
    }

    /**
     * Akun dengan hak istimewa tidak boleh menjadi target bypass admin
     * divisi; hanya Super Admin yang boleh menargetkannya.
     */
    public function isPrivilegedAccount(): bool
    {
        return $this->isSuperAdmin()
            || $this->isHrd()
            || $this->hasDivisionScope();
    }

    public function isHrd(): bool
    {
        return $this->hasRole(
            self::ROLE_HRD
        );
    }

    public function isUser(): bool
    {
        return $this->hasRole(
            self::ROLE_USER
        );
    }

    /**
     * Super Admin dan pemegang permission `division.view_all` boleh membaca
     * data dari seluruh divisi. Ini hanya membuka cakupan BACA; aksi tulis
     * tetap mengikuti permission dan policy masing-masing.
     */
    public function canViewAllDivisions(): bool
    {
        return $this->isSuperAdmin()
            || $this->can('division.view_all');
    }

    // ============================================
    // PERMISSION HELPERS
    // ============================================

    public function canViewUsers(): bool
    {
        return $this->can('user.view');
    }

    public function canCreateUsers(): bool
    {
        return $this->can('user.create');
    }

    public function canUpdateUsers(): bool
    {
        return $this->can('user.update');
    }

    public function canDeleteUsers(): bool
    {
        return $this->can('user.delete');
    }

    // ============================================
    // DIVISIONS
    // ============================================

    public function divisions(): BelongsToMany
    {
        return $this->belongsToMany(Division::class,'division_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    // ============================================
    // CAMPAIGNS
    // ============================================

    public function campaigns(): BelongsToMany
    {
        return $this->belongsToMany(
            Campaign::class, 'campaign_user')
            ->withTimestamps();
    }

    public function createdCampaigns(): HasMany
    {
        return $this->hasMany(Campaign::class, 'created_by');
    }

    // ============================================
    // NOTIFICATIONS
    // ============================================

    public function notifications(): HasMany
    {
        return $this->hasMany(
            Notification::class
        );
    }

    // ============================================
    // CHAT ROOMS
    // ============================================

    public function chatRooms(): BelongsToMany
    {
        return $this->belongsToMany(
            ChatRoom::class,
            'chat_room_user'
        )
            ->withPivot('last_read_at')
            ->withTimestamps();
    }


    // ============================================
    // DIVISION HELPERS
    // ============================================

    public function inDivision($divisionId): bool
    {
        return $this->divisions()
            ->where('divisions.id', $divisionId)
            ->exists();
    }

    /** Pemimpin kolaborasi: seluruh role ber-scope divisi dan Super Admin. */
    public function isCollaborationLeader(): bool
    {
        return $this->isSuperAdmin() || $this->hasDivisionScope();
    }

    /**
     * Tentukan apakah user boleh memilih target assignment.
     *
     * Kebijakan lintas divisi (hasil UAT): user mana pun boleh menugaskan
     * atau menambahkan user lain walau beda divisi. Satu-satunya guard yang
     * tersisa adalah target wajib terdaftar pada minimal satu division agar
     * setiap undangan lintas divisi memiliki pemilik divisi yang jelas dan
     * copy mirror punya destinasi yang valid.
     */
    public function canCoordinateAssignmentTo(User $target): bool
    {
        if ($this->isSuperAdmin() || $this->is($target) || $target->isSuperAdmin()) {
            return true;
        }

        return $target->divisions()->exists();
    }

    /**
     * Card collaborators lintas divisi boleh saling assign.
     *
     * Kebijakan lama (sesama satu divisi / via koordinator) sudah dilonggarkan
     * mengikuti permintaan UAT. Helper ini dipertahankan sebagai titik ekstensi
     * agar workflow form coordination tidak ikut berubah perilakunya.
     */
    public function canAssignCardMemberTo(User $target): bool
    {
        return $this->canCoordinateAssignmentTo($target);
    }



    // ============================================
    // ASSIGNMENTS
    // ============================================

    public function createdAssignments(): HasMany
    {
        return $this->hasMany(
            Assignment::class,
            'assigned_by'
        );
    }

    public function coordinatedAssignments(): HasMany
    {
        return $this->hasMany(
            Assignment::class,
            'coordinator_id'
        );
    }

    public function designedAssignments(): HasMany
    {
        return $this->hasMany(
            Assignment::class,
            'designer_id'
        );
    }

public function accessibleCampaigns()
{
    $query = Campaign::query()
        ->with([
            'workspace',
            'workspace.division',
            'members',
            'cards',
            'cards.assignees',
        ]);

    if ($this->canViewAllDivisions()) {
        return $query;
    }

    $userId = $this->id;
    $divisionIds = $this->hasDivisionScope()
        ? $this->divisions()->pluck('divisions.id')
        : collect();

    return $query->where(function ($campaignQuery) use ($userId, $divisionIds) {
        // Membership langsung tetap berlaku untuk semua role. Sebelumnya role
        // admin hanya diperiksa lewat division sehingga undangan lintas division
        // tidak pernah memperoleh brand/campaign yang memang ditugaskan kepadanya.
        $campaignQuery
            ->where('created_by', $userId)
            ->orWhereHas('members', function ($memberQuery) use ($userId) {
                $memberQuery->where('users.id', $userId);
            });

        if ($divisionIds->isNotEmpty()) {
            $campaignQuery->orWhereHas('workspace', function ($workspaceQuery) use ($divisionIds) {
                $workspaceQuery->whereIn('division_id', $divisionIds);
            });
        }

        // Undangan workspace lintas divisi dengan akses view_all/full: boleh
        // melihat seluruh campaign di workspace tersebut, selaras dengan
        // Workspace::grantsFullContentAccessTo().
        $campaignQuery->orWhereHas('workspace.members', function ($memberQuery) use ($userId) {
            $memberQuery
                ->where('users.id', $userId)
                ->whereIn('workspace_user.access', [
                    Workspace::ACCESS_VIEW_ALL,
                    Workspace::ACCESS_FULL,
                ]);
        });
    });
}

public function workspaces(): BelongsToMany
{
    return $this->belongsToMany(
        Workspace::class,
        'workspace_user',
        'user_id',
        'workspace_id'
    )->withPivot('access', 'source')->withTimestamps();
}

// ============================================
    // CARDS
    // ============================================

    public function cards(): BelongsToMany
    {
        return $this->belongsToMany(
            Card::class, 
            'card_user', 
            'user_id', 
            'card_id'
        )->withTimestamps();
    }

}
