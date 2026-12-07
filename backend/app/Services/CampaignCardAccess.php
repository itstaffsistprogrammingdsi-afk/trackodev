<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\Card;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Batas visibilitas isi campaign.
 *
 * Role dengan scope divisi (Manager/SPV/Admin/Koordinator), pembuat
 * campaign, dan tamu workspace view_all/full tetap melihat seluruh card.
 * Member biasa — termasuk assignee yang otomatis masuk campaign_user —
 * hanya melihat card tempat ia assignee atau card yang ia buat sendiri.
 *
 * Catatan: aturan ini hanya membatasi ISI campaign. Keanggotaan campaign
 * tetap dipakai sebagai gerbang untuk membuka halaman campaign/board.
 */
class CampaignCardAccess
{
    public function __construct(
        private CrossDivisionMirrorService $mirror
    ) {}

    public function scopeForCampaign(Builder|Relation $query, User $viewer, Campaign $campaign): void
    {
        if ($this->restrictsToPersonalCards($viewer, $campaign)) {
            $query->where(function (Builder $scope) use ($viewer): void {
                $scope
                    ->whereHas(
                        'assignees',
                        fn (Builder $assigneeQuery) => $assigneeQuery->where('users.id', $viewer->id)
                    )
                    ->orWhere('cards.created_by', $viewer->id);
            });
        }

        // Copy lintas divisi tetap memakai aturan privasi 5 pihak.
        $this->mirror->applyCopyVisibility($query, $viewer);
    }

    public function restrictsToPersonalCards(User $viewer, Campaign $campaign): bool
    {
        if ($viewer->canViewAllDivisions() || $viewer->hasDivisionScope()) {
            return false;
        }

        if ((string) $campaign->created_by === (string) $viewer->id) {
            return false;
        }

        return ! ($campaign->workspace?->grantsFullContentAccessTo($viewer) ?? false);
    }

    public function canViewCard(User $viewer, Card $card): bool
    {
        if ($card->is_cross_division_copy) {
            return $this->mirror->canViewCopy($viewer, $card);
        }

        $campaign = $card->board?->campaign;

        if (! $campaign) {
            return false;
        }

        // Assignee dan pembuat card selalu boleh membuka card-nya sendiri,
        // walau ia bukan member campaign (mis. akses lewat notifikasi).
        if ((string) $card->created_by === (string) $viewer->id) {
            return true;
        }

        if ($card->assignees()->where('users.id', $viewer->id)->exists()) {
            return true;
        }

        if ($this->restrictsToPersonalCards($viewer, $campaign)) {
            return false;
        }

        return $campaign->canBeAccessedBy($viewer);
    }
}
