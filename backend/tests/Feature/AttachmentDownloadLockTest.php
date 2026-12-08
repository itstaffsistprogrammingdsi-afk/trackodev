<?php

namespace Tests\Feature;

use App\Models\Board;
use App\Models\Campaign;
use App\Models\Card;
use App\Models\CardAttachment;
use App\Models\Division;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttachmentDownloadLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_old_pdf_is_locked_for_regular_member_but_open_for_super_admin(): void
    {
        Storage::fake('public');
        [$member, $attachment] = $this->oldPdfAttachment();

        Sanctum::actingAs($member);
        $this->getJson("/api/attachments/{$attachment->id}/download")
            ->assertForbidden()
            ->assertJsonPath('code', 'attachment_download_locked');

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(User::ROLE_SUPER_ADMIN);

        Sanctum::actingAs($superAdmin);
        $this->get("/api/attachments/{$attachment->id}/download")
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    public function test_recent_pdf_is_still_downloadable_by_regular_member(): void
    {
        Storage::fake('public');
        [$member, $attachment] = $this->oldPdfAttachment(now()->subDays(5));

        Sanctum::actingAs($member);
        $this->get("/api/attachments/{$attachment->id}/download")
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    public function test_super_admin_sees_unlocked_flag_in_card_payload(): void
    {
        Storage::fake('public');
        [, $attachment] = $this->oldPdfAttachment();

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($superAdmin);

        $response = $this->getJson("/api/cards/{$attachment->card_id}")->assertOk();

        $item = collect($response->json('data.attachments'))
            ->firstWhere('id', $attachment->id);

        $this->assertNotNull($item);
        $this->assertFalse($item['is_download_locked']);
    }

    /**
     * @return array{0: User, 1: CardAttachment}
     */
    private function oldPdfAttachment(mixed $createdAt = null): array
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $member->assignRole(User::ROLE_USER);

        $division = Division::create([
            'name' => 'DKV Download Lock',
            'slug' => 'dkv-download-lock-'.str()->random(6),
        ]);
        $division->users()->attach([
            $owner->id => ['role' => 'member'],
            $member->id => ['role' => 'member'],
        ]);

        $workspace = Workspace::create([
            'division_id' => $division->id,
            'name' => 'Workspace Download Lock',
        ]);

        $campaign = Campaign::create([
            'workspace_id' => $workspace->id,
            'created_by' => $owner->id,
            'name' => 'Campaign Download Lock',
            'type' => 'group',
        ]);
        $campaign->members()->attach([$owner->id, $member->id]);

        $board = Board::create([
            'campaign_id' => $campaign->id,
            'name' => 'Done',
            'type' => 'done',
            'order' => 1,
        ]);

        $card = Card::create([
            'board_id' => $board->id,
            'created_by' => $owner->id,
            'title' => 'Card dengan PDF lama',
            'status' => 'completed',
            'order' => 1,
        ]);
        $card->assignees()->attach($member->id);

        $attachment = CardAttachment::create([
            'card_id' => $card->id,
            'uploaded_by' => $owner->id,
            'file_name' => 'Yusuf Baharuddin.pdf',
            'file_path' => 'attachments/yusuf-baharuddin.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 1024,
            'attachment_type' => 'file',
            'quantity' => 1,
        ]);

        $attachment->forceFill([
            'created_at' => $createdAt ?? now()->subMonths(2),
        ])->save();

        Storage::disk('public')->put($attachment->file_path, 'pdf-content');

        return [$member, $attachment];
    }
}
