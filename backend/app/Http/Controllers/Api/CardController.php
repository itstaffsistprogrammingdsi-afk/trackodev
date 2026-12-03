<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CardResource;
use App\Jobs\SendCardAssignedEmailJob;
// use App\Mail\CardAssignedMail;
use App\Models\Board;
use App\Models\Brand;
use App\Models\Campaign;
use App\Models\Card;
use App\Models\CardAttachment;
use App\Models\CardBriefAttachment;
use App\Models\CardComment;
use App\Models\Label;
use App\Models\User;
use App\Models\Notification;
use App\Services\ActivityLogService;
use App\Services\RichTextService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
// use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CardController extends Controller
{
    private const ATTACHMENT_MAX_SIZE_KB = 11254;

    private const ATTACHMENT_ALLOWED_EXTENSIONS = 'pdf,png,jpg,jpeg,gif,webp,svg,bmp,tif,tiff,doc,docx,xls,xlsx,ppt,pptx,csv,txt,rtf,odt,ods,odp,zip,rar,7z,mp3,wav,m4a,mp4,mov,avi,mkv,webm';
    /*
    |----------------------------------------------------------------------
    | ACCESS CONTROL
    |----------------------------------------------------------------------
    */

    protected function canAccessCampaign(Campaign $campaign): bool
    {
        $user = auth()->user();

        return $user !== null && $campaign->canBeAccessedBy($user);
    }

    protected function authorizeBoard(Board $board): void
    {
        $campaign = $board->campaign;

        abort_unless(
            $campaign && $this->canAccessCampaign($campaign),
            403,
            'Unauthorized'
        );
    }

    protected function authorizeCard(Card $card): void
    {
        // Copy lintas divisi memakai aturan visibilitas 5 pihak sendiri
        // (assignee, pemberi assign, admin division pemilik, pemegang
        // card.mirror.view, super admin) — bukan keanggotaan campaign.
        if ($card->is_cross_division_copy) {
            $card->loadMissing('board.campaign.workspace.division');

            abort_unless(
                app(\App\Services\CrossDivisionMirrorService::class)
                    ->canViewCopy(auth()->user(), $card),
                403,
                'Anda tidak memiliki akses ke copy lintas divisi ini.'
            );

            return;
        }

        $campaign = $card->board?->campaign;

        abort_unless(
            $campaign && $this->canAccessCampaign($campaign),
            403,
            'Unauthorized'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | BOARD TYPE -> STATUS
    |--------------------------------------------------------------------------
    | Single source of truth untuk board type mana yang dianggap "selesai".
    | store() dan move() dulu masing-masing punya daftar sendiri yang beda
    | (store() kenal 'selesai' tapi tidak 'qc_done', move() sebaliknya, dan
    | store() case-sensitive sementara move() tidak) — akibatnya card yang
    | di-drag ke board type 'selesai' tidak pernah tercatat completed_at,
    | jadi tidak pernah muncul di laporan "Task Selesai". Semua pemanggil
    | wajib lewat sini supaya definisi "selesai" selalu konsisten.
    */

    protected function isCompletedBoardType(?string $boardType): bool
    {
        return in_array(
            strtolower($boardType ?? ''),
            ['done', 'finished', 'complete', 'selesai', 'qc_done'],
            true
        );
    }

    /**
     * Create the one notification consumed by web real-time and mobile
     * native-notification clients. The email is dispatched separately so a
     * mail outage can never roll back the assignment itself.
     */
    protected function createAssignmentNotification(
        Card $card,
        User $assignee,
        User $actor
    ): void {
        $card->loadMissing('board.campaign.workspace.division');

        $board = $card->board;
        $campaign = $board?->campaign;
        $workspace = $campaign?->workspace;
        $division = $workspace?->division;
        $isCrossDivision = $division !== null
            && ! $assignee->divisions()->whereKey($division->id)->exists();
        $sourceSuffix = $isCrossDivision
            ? " dari divisi '{$division->name}'"
            : '';

        Notification::create([
            'user_id' => $assignee->id,
            'type' => 'task_assigned',
            'title' => $isCrossDivision ? 'Tugas lintas divisi' : 'Tugas baru',
            'body' => "{$actor->name} menugaskan Anda pada task '{$card->title}'{$sourceSuffix}.",
            'data' => [
                'card_id' => $card->id,
                'board_id' => $board?->id,
                'campaign_id' => $campaign?->id,
                'workspace_id' => $workspace?->id,
                'assigned_by' => $actor->id,
                'cross_division' => $isCrossDivision,
                'source_division_id' => $division?->id,
                'source_division_name' => $division?->name,
            ],
            'is_read' => false,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CARD
    |--------------------------------------------------------------------------
    */

    public function index(Board $board): JsonResponse
    {
        $this->authorizeBoard($board);

        $cards = $board
            ->cards()
            ->with([
                'creator',
                'assignees',
                'tasks.subtasks',
                'labels',
                'brands',
                'board',
                'attachments',
                'comments',
                'sourceDivision:id,name',
                'mirroredBy:id,name',

            ])
            ->orderBy('order')
            ->orderBy('created_at')
            ->get();

        return response()->json([
            'data' => CardResource::collection($cards),
        ]);
    }

    /**
     * Cards assigned directly to the authenticated user, termasuk copy
     * mirror lintas divisi (copy adalah card penuh dengan assignee sendiri).
     */
    public function myCards(Request $request): JsonResponse
    {
        $user = $request->user();

        // include_unassigned: sertakan card yang BELUM punya assignee di
        // campaign milik/ikuti user. Dipakai My Work agar card yang dibuat
        // admin di board anggota (mis. di campaign "Eggy 2026") tetap
        // terlihat dan bisa diambil sendiri oleh pemiliknya. Default tidak
        // berubah demi kompatibilitas konsumen lama (mobile, dsb).
        $includeUnassigned = $request->boolean('include_unassigned');

        $cards = Card::query()
            ->where(function ($scopeQuery) use ($user, $includeUnassigned) {
                $scopeQuery->whereHas(
                    'assignees',
                    fn ($assigneeQuery) => $assigneeQuery->whereKey($user->id)
                );

                if (! $includeUnassigned) {
                    return;
                }

                $scopeQuery->orWhere(function ($unassignedQuery) use ($user) {
                    $unassignedQuery
                        ->whereDoesntHave('assignees')
                        ->whereHas('board.campaign', fn ($campaignQuery) => $campaignQuery
                            ->where('created_by', $user->id)
                            ->orWhereHas('members', fn ($memberQuery) => $memberQuery
                                ->where('users.id', $user->id)));
                });
            })
            ->with([
                'creator',
                'assignees',
                'labels',
                'brands',
                'board.campaign.workspace.division',
                'board.campaign.boards',
                'sourceDivision:id,name',
                'mirroredBy:id,name',
            ])
            ->withCount(['tasks', 'completedTasks']);

        // Copy lintas divisi milik orang lain tetap tidak boleh bocor lewat
        // jalur "belum ada pemilik".
        app(\App\Services\CrossDivisionMirrorService::class)
            ->applyCopyVisibility($cards, $user);

        $cards = $cards
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => CardResource::collection($cards),
        ]);
    }

    /**
     * Return only the safe, reusable fields for the duplicate-card form.
     * Reusable taxonomy (labels and brands) is included so the form can show
     * preselected values and let the user adjust them. Operational data
     * (assignees, dates, attachments, comments, QC and submission fields) is
     * deliberately not exposed as a copy payload.
     */
    public function duplicateDraft(Card $card): JsonResponse
    {
        $this->authorizeCard($card);

        $card->load(['board', 'tasks.subtasks', 'labels', 'brands']);

        $availableLabels = Label::query()
            ->select(['id', 'name', 'color'])
            ->orderBy('name')
            ->get();
        // Brand is a shared catalog in the card UI. Cards may attach a brand
        // from another campaign, so do not narrow duplicate choices to the
        // source card's campaign. This matches CardBrandController::attach.
        $availableBrands = Brand::query()
            ->select(['id', 'name', 'color', 'campaign_id'])
            ->orderByRaw('LOWER(name)')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => [
                'source_card_id' => (string) $card->id,
                'board_id' => (string) $card->board_id,
                'campaign_id' => (string) $card->board?->campaign_id,
                'title' => $card->title,
                'description' => RichTextService::sanitize($card->description),
                'labels' => $card->labels->map(fn ($label) => [
                    'id' => (string) $label->id,
                    'name' => $label->name,
                    'color' => $label->color,
                ])->values()->all(),
                'brands' => $card->brands->map(fn ($brand) => [
                    'id' => (string) $brand->id,
                    'name' => $brand->name,
                    'color' => $brand->color,
                ])->values()->all(),
                'available_labels' => $availableLabels->map(fn ($label) => [
                    'id' => (string) $label->id,
                    'name' => $label->name,
                    'color' => $label->color,
                ])->values()->all(),
                'available_brands' => $availableBrands->map(fn ($brand) => [
                    'id' => (string) $brand->id,
                    'name' => $brand->name,
                    'color' => $brand->color,
                ])->values()->all(),
                'tasks' => $card->tasks->map(fn ($task) => [
                    'title' => $task->title,
                    'order' => (int) $task->order,
                    'subtasks' => $task->subtasks->map(fn ($subtask) => [
                        'title' => $subtask->title,
                        'order' => (int) $subtask->order,
                    ])->values()->all(),
                ])->values()->all(),
            ],
        ]);
    }

    public function store(Request $request, Board $board): JsonResponse
    {
        $this->authorizeBoard($board);

        $validated = $request->validate([
            'title'       => 'required|string|max:255',
            'description' => 'nullable|string|max:50000',
            'priority'    => 'nullable|in:low,medium,high,urgent',
            'due_date'    => 'nullable|date',
            'duplicate_from_card_id' => 'nullable|uuid|exists:cards,id',
            'label_ids' => 'sometimes|array',
            'label_ids.*' => 'uuid|exists:labels,id',
            'brand_ids' => 'sometimes|array',
            'brand_ids.*' => 'uuid|exists:brands,id',

            'assignees'   => 'nullable|array',
            'assignees.*' => 'uuid|exists:users,id',

            // Opsi mirror per assignee (dipilih di form tambah-task):
            // campaign tujuan eksplisit dan/atau instruksi buatkan campaign.
            'assignee_targets'   => 'nullable|array',
            'assignee_targets.*' => 'nullable|uuid|exists:campaigns,id',
            'create_campaigns'   => 'nullable|array',
            'create_campaigns.*' => 'nullable|string|max:255',
            'force_inbox'        => 'nullable|array',
            'force_inbox.*'      => 'uuid|exists:users,id',
        ]);

        $user = auth()->user();

        $sourceCard = null;
        if (! empty($validated['duplicate_from_card_id'])) {
            $sourceCard = Card::query()
                ->whereKey($validated['duplicate_from_card_id'])
                ->with(['tasks.subtasks', 'labels', 'brands'])
                ->firstOrFail();

            // A duplicate is created in the source card's board in v1. This
            // prevents a forged source id from cloning a card into another
            // campaign/board and keeps board status normalization consistent.
            abort_unless(
                (string) $sourceCard->board_id === (string) $board->id,
                422,
                'Card sumber harus berada di board yang sama.'
            );

            $this->authorizeCard($sourceCard);

            $selectedBrandIds = array_key_exists('brand_ids', $validated)
                ? array_values(array_unique($validated['brand_ids']))
                : $sourceCard->brands->modelKeys();
        }

        $lastOrder = $board->cards()->max('order') ?? 0;

        $initialStatus = match (true) {
            $this->isCompletedBoardType($board->type) => 'completed',
            in_array(strtolower($board->type ?? ''), ['progress', 'in_progress', 'doing']) => 'in_progress',
            default => 'todo',
        };

        $assignees = $validated['assignees'] ?? [];

        if (! empty($assignees)) {
            $assigneeUsers = User::query()->whereKey($assignees)->get();

            abort_unless(
                $assigneeUsers->count() === count(array_unique($assignees))
                    && $assigneeUsers->every(
                        fn (User $candidate) => $user->canAssignCardMemberTo($candidate)
                    ),
                403,
                'Anda tidak dapat menugaskan salah satu user yang dipilih secara langsung.'
            );

            // Pra-validasi campaign tujuan eksplisit SEBELUM card dibuat agar
            // pilihan yang salah langsung 422 (bukan copy yang hilang diam-diam).
            $mirror = app(\App\Services\CrossDivisionMirrorService::class);
            $board->loadMissing('campaign.workspace.division');
            $sourceDivisionId = $board->campaign?->workspace?->division_id
                ? (string) $board->campaign->workspace->division_id
                : null;

            foreach ($assigneeUsers as $assigneeUser) {
                $explicitTarget = $validated['assignee_targets'][(string) $assigneeUser->id] ?? null;

                if ($explicitTarget) {
                    $targetDivision = $mirror->targetDivisionFor($assigneeUser, $sourceDivisionId);

                    if (! $mirror->findTargetCampaign($explicitTarget, $assigneeUser, $targetDivision, false)) {
                        throw ValidationException::withMessages([
                            'assignee_targets.'.$assigneeUser->id => 'Campaign tujuan tidak valid untuk user yang dipilih.',
                        ]);
                    }
                }
            }
        }

        DB::beginTransaction();

        try {

            \Log::info('CARD STORE START');

            $card = $board->cards()->create([
                'title'       => $validated['title'],
                'description' => RichTextService::sanitize($validated['description'] ?? null),
                'priority'    => $validated['priority'] ?? 'medium',
                'due_date'    => $validated['due_date'] ?? null,
                'copied_from_card_id' => $sourceCard?->id,
                'created_by'  => $user->id,
                'order'       => $lastOrder + 1,
                'status'      => $initialStatus,
                'completed_at' => $initialStatus === 'completed' ? now() : null,
            ]);

            \Log::info('CARD CREATED', [
                'card_id' => $card->id,
            ]);

            if ($sourceCard) {
                $selectedLabelIds = array_key_exists('label_ids', $validated)
                    ? array_values(array_unique($validated['label_ids']))
                    : $sourceCard->labels->modelKeys();

                $card->labels()->sync($selectedLabelIds);
                $card->brands()->sync($selectedBrandIds);

                foreach ($sourceCard->tasks as $sourceTask) {
                    $task = $card->tasks()->create([
                        'title' => $sourceTask->title,
                        'is_completed' => false,
                        'order' => $sourceTask->order,
                    ]);

                    foreach ($sourceTask->subtasks as $sourceSubtask) {
                        $task->subtasks()->create([
                            'title' => $sourceSubtask->title,
                            'is_completed' => false,
                            'order' => $sourceSubtask->order,
                        ]);
                    }
                }
            }

            if (!empty($assignees)) {

                \Log::info('SYNC ASSIGNEES START', [
                    'assignees' => $assignees,
                ]);

                $card->assignees()->syncWithoutDetaching($assignees);

                \Log::info('SYNC ASSIGNEES SUCCESS');

                if ($board->campaign) {

                    \Log::info('SYNC CAMPAIGN MEMBERS START', [
                        'campaign_id' => $board->campaign->id,
                    ]);

                    $board->campaign
                        ->members()
                        ->syncWithoutDetaching($assignees);

                    \Log::info('SYNC CAMPAIGN MEMBERS SUCCESS');

                    // ========================================
                    // AUTO JOIN WORKSPACE
                    // ========================================
                    // Supaya assignee juga tercatat sebagai member
                    // workspace (konsisten dengan alur addMember() di
                    // CampaignController), kalau tidak, Workspace::
                    // canBeAccessedBy() bisa menolak orang yang harusnya
                    // sudah legit terlibat di campaign ini.

                    $board->campaign
                        ->workspace
                        ?->members()
                        ->syncWithoutDetaching($assignees);
                }
            }

            DB::commit();

            \Log::info('CARD COMMIT SUCCESS');
        } catch (\Throwable $e) {

            DB::rollBack();

            \Log::error('CARD STORE ERROR', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            throw $e;
        }

        $card->load([
            'creator',
            'assignees',
            'board',
        ]);

        /**
         * Email tidak boleh menggagalkan create card
         */
        if (!empty($assignees)) {

            foreach ($card->assignees as $assignee) {

                try {

                    SendCardAssignedEmailJob::dispatch(
                        $card->id,
                        $assignee->id,
                        $user->id
                    );

                    $this->createAssignmentNotification($card, $assignee, $user);
                } catch (\Throwable $e) {

                    \Log::error('SEND EMAIL AND NOTIFICATION ERROR', [
                        'message' => $e->getMessage(),
                        'assignee_id' => $assignee->id,
                    ]);
                }
            }
        }

        // ========================================
        // NOTIFIKASI + AUTO-JOIN ADMIN DIVISI ASAL
        // ========================================
        // Saat assignee berasal dari divisi lain, admin divisi asal diberi
        // tahu dan dijadikan member campaign agar bisa memonitoring.
        // Kegagalan tidak boleh menggagalkan pembuatan card.

        if (! empty($assignees) && $board->campaign) {
            try {
                app(\App\Services\DivisionAdminNotifier::class)->notifyAndJoin(
                    $board->campaign,
                    $assignees,
                    (string) $user->id,
                    ['type' => 'card.cross_division_assigned', 'card' => $card]
                );
            } catch (\Throwable $e) {
                \Log::warning('DIVISION ADMIN NOTIFY (CARD STORE) ERROR', [
                    'card_id' => $card->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        ActivityLogService::log(
            $user,
            'card',
            (string) $card->id,
            'created',
            "Membuat card '{$card->title}' di board '{$board->name}'",
            [
                'card_id' => $card->id,
                'board_id' => $board->id,
                'campaign_id' => $board->campaign?->id,
                'workspace_id' => $board->campaign?->workspace_id,
                'copied_from_card_id' => $sourceCard?->id,
            ]
        );

        // ========================================
        // MIRROR LINTAS DIVISI
        // ========================================
        // Assignee beda division otomatis mendapat copy fisik di division-nya:
        // campaign pilihan form, campaign yang diminta dibuatkan, campaign
        // miliknya yang cocok nama, atau Inbox. Kegagalan mirror tidak boleh
        // menggagalkan pembuatan card (kecuali pilihan yang sudah
        // divalidasi bermasalah — diteruskan agar user tahu).

        $copyCampaigns = [];

        if (! empty($assignees)) {
            try {
                $mirror = app(\App\Services\CrossDivisionMirrorService::class);

                foreach ($card->assignees as $assignee) {
                    $assigneeId = (string) $assignee->id;
                    $copy = $mirror->ensureMirror(
                        $card,
                        $assignee,
                        $user,
                        $validated['assignee_targets'][$assigneeId] ?? null,
                        array_key_exists($assigneeId, $validated['create_campaigns'] ?? []),
                        $validated['create_campaigns'][$assigneeId] ?? null,
                        in_array($assigneeId, $validated['force_inbox'] ?? [], true)
                    );

                    if ($copy) {
                        $copy->loadMissing('board.campaign.workspace.division');
                        $copyCampaigns[$assigneeId] = $copy->board?->campaign ? [
                            'id' => $copy->board->campaign->id,
                            'name' => $copy->board->campaign->name,
                            'is_inbox' => $copy->board->campaign->name === \App\Services\CrossDivisionMirrorService::INBOX_CAMPAIGN_NAME,
                            'workspace_id' => $copy->board->campaign->workspace_id,
                        ] : null;
                    }
                }
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
                throw $e;
            } catch (\Illuminate\Validation\ValidationException $e) {
                throw $e;
            } catch (\Throwable $e) {
                \Log::warning('CROSS DIVISION MIRROR ERROR', [
                    'card_id' => $card->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => 'Card berhasil dibuat.',
            'data' => new CardResource($card),
            'copy_campaigns' => $copyCampaigns,
        ], 201);
    }

    public function show(Card $card): JsonResponse
    {
        $this->authorizeCard($card);

        $card->load([
            'creator',
            'assignees',
            'tasks.subtasks',
            'labels',
            'brands',
            'attachments',
            'comments.user',
            'comments.replies.user',
            'board.campaign.workspace.division',
            'board.campaign.boards',
            'briefAttachments',
            'sourceDivision:id,name',
            'mirroredBy:id,name',
        ]);

        return response()->json([
            'data' => new CardResource($card),
        ]);
    }

    /**
     * Return assignable users for a card's member picker.
     *
     * Kebijakan lintas divisi (hasil UAT): picker menampilkan roster division
     * pemilik card terlebih dahulu, dilanjutkan user lain (lintas division
     * maupun belum ber-division) agar pencarian selalu menemukan user yang
     * ada di User Management. Flag can_assign/has_division memberi tahu UI
     * siapa yang bisa di-assign; endpoint assign tetap menjadi otoritas
     * final (target wajib minimal satu division).
     */
    public function memberCandidates(Request $request, Card $card): JsonResponse
    {
        $this->authorizeCard($card);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $card->loadMissing('board.campaign.workspace.division');
        $division = $card->board?->campaign?->workspace?->division;

        $candidates = app(\App\Services\CrossDivisionMirrorService::class)
            ->memberCandidates(
                $division,
                $request->user(),
                $validated['search'] ?? null,
                $validated['limit'] ?? 100
            );

        return response()->json(['data' => $candidates]);
    }

    /**
     * Kandidat campaign tujuan untuk copy mirror milik target user.
     * Dipakai picker "campaign tujuan" saat assign lintas divisi.
     */
    public function receivingCampaigns(Request $request, Card $card): JsonResponse
    {
        $this->authorizeCard($card);

        $validated = $request->validate([
            'user_id' => 'required|uuid|exists:users,id',
        ]);

        $target = User::findOrFail($validated['user_id']);

        abort_unless(
            $request->user()->canAssignCardMemberTo($target),
            403,
            'Hanya user yang terdaftar pada minimal satu division yang dapat di-assign.'
        );

        $mirror = app(\App\Services\CrossDivisionMirrorService::class);
        $sourceDivisionId = $card->board?->campaign?->workspace?->division_id
            ? (string) $card->board->campaign->workspace->division_id
            : null;

        $candidates = $mirror->receivingCandidates($target)
            ->filter(fn ($campaign) => ! $sourceDivisionId
                || (string) $campaign->workspace?->division_id !== (string) $sourceDivisionId)
            ->values();

        return response()->json([
            'data' => $candidates->map(fn ($campaign) => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'type' => $campaign->type,
                'is_name_match' => (bool) $campaign->getAttribute('is_name_match'),
                'workspace' => $campaign->workspace ? [
                    'id' => $campaign->workspace->id,
                    'name' => $campaign->workspace->name,
                ] : null,
                'division' => $campaign->workspace?->division ? [
                    'id' => $campaign->workspace->division->id,
                    'name' => $campaign->workspace->division->name,
                ] : null,
            ])->values(),
            'suggested_name' => \App\Services\CrossDivisionMirrorService::suggestedCampaignName($target),
        ]);
    }

    public function update(Request $request, Card $card): JsonResponse
    {
        $this->authorizeCard($card);

        $request->validate([
            'title'       => 'sometimes|string|max:255',
            'description' => 'nullable|string|max:50000',
            'priority'    => 'nullable|in:low,medium,high,urgent',
            'due_date'    => 'nullable|date',
        ]);

        // Simpan nilai lama
        $oldTitle = $card->title;
        $oldDescription = $card->description;
        $oldPriority = $card->priority;
        $oldDueDate = $card->due_date;

        if ($request->has('due_date')) {
            abort_unless(
                $this->canEditDueDate($request->user(), $card),
                403,
                'Hanya pembuat card, Admin, atau Super Admin yang dapat mengubah due date.'
            );
        }

        $data = $request->only([
            'title',
            'description',
            'priority',
            'due_date',
        ]);

        if ($request->has('description')) {
            $data['description'] = RichTextService::sanitize($request->input('description'));
        }

        $card->update($data);

        if (
            $request->filled('due_date') &&
            $oldDueDate?->format('Y-m-d H:i:s')
            !== $card->due_date?->format('Y-m-d H:i:s')
        ) {
            $card->update([
                'due_reminder_stage' => 'none',
                'due_reminder_last_sent_at' => null,
                'due_reminder_lock_until' => null,
            ]);
        }

        $card->load([
            'creator',
            'assignees',
            'tasks.subtasks',
            'labels',
            'brands',
            'board',
            'attachments',
            'briefAttachments',
            'sourceDivision:id,name',
            'mirroredBy:id,name',
        ]);

        // Activity detail perubahan title
        if (
            $request->has('title') &&
            $oldTitle !== $card->title
        ) {
            ActivityLogService::log(
                $request->user(),
                'card',
                (string) $card->id,
                'title_updated',
                "Mengubah judul card dari '{$oldTitle}' menjadi '{$card->title}'",
                [
                    'card_id' => $card->id,
                    'old_value' => $oldTitle,
                    'new_value' => $card->title,
                ]
            );
        }

        // Activity detail perubahan description
        if (
            $request->has('description') &&
            $oldDescription !== $card->description
        ) {
            ActivityLogService::logCoalesced(
                $request->user(),
                'card',
                (string) $card->id,
                'description_updated',
                "Mengubah deskripsi card",
                ['card_id' => $card->id]
            );
        }

        // Activity detail perubahan priority
        if (
            $request->has('priority') &&
            $oldPriority !== $card->priority
        ) {
            ActivityLogService::log(
                $request->user(),
                'card',
                (string) $card->id,
                'priority_updated',
                "Mengubah prioritas dari '{$oldPriority}' menjadi '{$card->priority}'",
                [
                    'card_id' => $card->id,
                    'old_value' => $oldPriority,
                    'new_value' => $card->priority,
                ]
            );
        }

        // Activity detail perubahan due date
        if (
            $request->has('due_date') &&
            $oldDueDate?->format('Y-m-d H:i:s')
            !== $card->due_date?->format('Y-m-d H:i:s')
        ) {
            $dueDateAction = $oldDueDate === null
                ? 'due_date_added'
                : ($card->due_date === null ? 'due_date_removed' : 'due_date_updated');
            $dueDateDescription = match ($dueDateAction) {
                'due_date_added' => 'Menambahkan due date ' . $card->due_date?->format('d M Y H:i'),
                'due_date_removed' => 'Menghapus due date',
                default => 'Mengubah due date menjadi ' . $card->due_date?->format('d M Y H:i'),
            };

            ActivityLogService::log(
                $request->user(),
                'card',
                (string) $card->id,
                $dueDateAction,
                $dueDateDescription,
                [
                    'card_id' => $card->id,
                    'old_value' => $oldDueDate?->format('d M Y H:i'),
                    'new_value' => $card->due_date?->format('d M Y H:i'),
                ]
            );
        }


        // ========================================
        // MIRROR LINTAS DIVISI (dua arah, real-time)
        // ========================================
        // Perubahan judul/deskripsi/priority/due_date dipropagasikan ke
        // seluruh copy. 409 = tabrakan edit bersamaan -> popup di frontend.

        try {
            app(\App\Services\CrossDivisionMirrorService::class)
                ->propagateFields($card, $request->user());
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION FIELD MIRROR ERROR', [
                'card_id' => $card->id,
                'message' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'message' => 'Card berhasil diupdate.',
            'data'    => new CardResource($card),
        ]);
    }

    /**
     * Due date (termasuk mengosongkannya) dapat diedit oleh pembuat card,
     * akun administratif, atau assignee (termasuk di copy keluarga mirror
     * agar perubahan dua arah benar-benar bisa terjadi).
     */
    protected function canEditDueDate(User $user, Card $card): bool
    {
        if (
            $user->isSuperAdmin()
            || $user->hasDivisionScope()
            || (string) $card->created_by === (string) $user->id
        ) {
            return true;
        }

        return $card->assignees()->where('users.id', $user->id)->exists()
            || Card::query()
                ->where(fn ($familyQuery) => $familyQuery
                    ->whereKey($card->parent_card_id ?? $card->id)
                    ->orWhere('parent_card_id', $card->parent_card_id ?? $card->id))
                ->whereHas('assignees', fn ($assigneeQuery) => $assigneeQuery
                    ->where('users.id', $user->id))
                ->exists();
    }

    public function briefAttachments(Card $card): JsonResponse
    {

        $this->authorizeCard($card);

        return response()->json([
            'data' => $card->briefAttachments
        ]);
    }

    public function addBriefAttachment(Request $request, Card $card): JsonResponse
    {

        $this->authorizeCard($card);

        $request->validate([

            'type' => 'required|in:file,link',

            'link_url' => [
                'required_if:type,link',
                'nullable',
                'url',
            ],

            'file' => [
                'required_if:type,file',
                'nullable',
                'file',
                'mimes:'.self::ATTACHMENT_ALLOWED_EXTENSIONS,
                'max:'.self::ATTACHMENT_MAX_SIZE_KB,
            ],
        ]);

        $data = [

            'card_id' => $card->id,

            'uploaded_by' => auth()->id(),

            'attachment_type' => $request->type,
        ];

        if ($request->type === 'file') {

            $file = $request->file('file');

            $path = $file->store(
                'brief-attachments',
                'public'
            );

            $data['file_name'] = $file->getClientOriginalName();

            $data['file_path'] = $path;

            $data['file_type'] = $file->getMimeType();

            $data['file_size'] = $file->getSize();
        } else {

            $data['link_url'] = $request->link_url;
        }

        $attachment =
            CardBriefAttachment::create($data);

        $attachmentName = $attachment->file_name
            ?: $attachment->link_url;

        try {
            $attachment->loadMissing('card');
            app(\App\Services\CrossDivisionMirrorService::class)->syncBriefAttachmentCreated($attachment, auth()->user());
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION BRIEF MIRROR ERROR', ['attachment_id' => $attachment->id ?? null, 'message' => $e->getMessage()]);
        }

        ActivityLogService::log(
            $request->user(),
            'card_brief_attachment',
            (string) $attachment->id,
            'created',
            "Menambahkan brief attachment '{$attachmentName}' di card '{$card->title}' di board '{$card->board->name}'",
            [
                'card_id' => $card->id,
                'attachment_id' => $attachment->id,
            ]
        );

        return response()->json([
            'message' => 'Brief attachment berhasil ditambahkan.',
            'data' => $attachment,
        ], 201);
    }

    public function removeBriefAttachment(
        CardBriefAttachment $attachment
    ): JsonResponse {

        $card = Card::findOrFail(
            $attachment->card_id
        );

        $this->authorizeCard($card);

        $attachment->loadMissing('card');

        try {
            app(\App\Services\CrossDivisionMirrorService::class)->syncBriefAttachmentDeleted($attachment, auth()->user());
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION BRIEF MIRROR ERROR', ['attachment_id' => $attachment->id, 'message' => $e->getMessage()]);
        }

        // File fisik dipakai bersama copy mirror — hapus hanya bila tidak
        // ada family lain yang memakai path yang sama.
        $familyIds = $attachment->card ? $attachment->card->familyIds() : [$attachment->card_id];
        $sharedInFamily = CardBriefAttachment::query()
            ->where('id', '!=', $attachment->id)
            ->whereIn('card_id', $familyIds)
            ->where('file_path', $attachment->file_path)
            ->exists();

        if (
            ! $sharedInFamily &&
            $attachment->file_path &&
            Storage::disk('public')->exists(
                $attachment->file_path
            )
        ) {
            Storage::disk('public')->delete(
                $attachment->file_path
            );
        }

        $attachment->delete();

        $attachmentName = $attachment->file_name
            ?: $attachment->link_url;

        ActivityLogService::log(
            auth()->user(),
            'card_brief_attachment',
            (string) $attachment->id,
            'deleted',
            "Menghapus brief attachment '{$attachmentName}' di card '{$card->title}' di board '{$card->board->name}'",
            [
                'card_id' => $card->id,
                'attachment_id' => $attachment->id,
            ]
        );

        return response()->json([
            'message' => 'Brief attachment berhasil dihapus.'
        ]);
    }

    public function downloadBriefAttachment(
        CardBriefAttachment $attachment
    ) {

        $card = Card::findOrFail(
            $attachment->card_id
        );

        $this->authorizeCard($card);

        if (
            !$attachment->file_path ||
            !Storage::disk('public')->exists($attachment->file_path)
        ) {
            return response()->json([
                'message' => 'File tidak tersedia.',
            ], 404);
        }

        ActivityLogService::log(
            auth()->user(),
            'card_brief_attachment',
            (string) $attachment->id,
            'downloaded',
            "Mengunduh brief attachment '{$attachment->file_name}' di card '{$card->title}' di board '{$card->board->name}'"
        );

        return Storage::disk('public')->download(
            $attachment->file_path,
            $attachment->file_name
        );
    }
    public function move(Request $request, Card $card): JsonResponse
    {
        $request->validate([
            'board_id' => 'required|uuid|exists:boards,id',
            'order'    => 'nullable|integer|min:0',
        ]);

        $board = Board::findOrFail($request->input('board_id'));

        $this->authorizeCard($card);
        $this->authorizeBoard($board);

        if ($card->board?->campaign_id !== $board->campaign_id) {
            return response()->json([
                'message' => 'Card hanya dapat dipindahkan ke board dalam campaign yang sama.',
                'errors' => ['board_id' => ['Board tujuan berada di campaign yang berbeda.']],
            ], 422);
        }

        $sourceBoard = $card->board;
        $lastOrder = $board
            ->cards()
            ->where('id', '!=', $card->id)
            ->max('order');

        // ========================================
        // STATUS NORMALIZATION
        // ========================================
        $boardType = strtolower($board->type ?? '');

        $status = match (true) {
            $this->isCompletedBoardType($boardType) => 'completed',
            in_array($boardType, ['progress', 'in_progress', 'doing'])        => 'in_progress',
            in_array($boardType, ['request', 'backlog', 'todo', 'start'])     => 'todo',
            default                                                           => 'in_progress',
        };

        // ========================================
        // UPDATE DATA
        // ========================================
        $updateData = [
            'board_id' => $board->id,
            'order'    => $request->input('order', ($lastOrder ?? 0) + 1),
            'status'   => $status,
        ];

        // ========================================
        // COMPLETED AT (HISTORI SELESAI)
        // ========================================
        if ($status === 'completed') {

            if (is_null($card->completed_at)) {
                $updateData['completed_at'] = now();
            }
        } else {

            $updateData['completed_at'] = null;
        }

        $card->update($updateData);

        if ($sourceBoard?->id !== $board->id) {
            ActivityLogService::log(
                auth()->user(),
                'card',
                (string) $card->id,
                'moved',
                "Memindahkan card '{$card->title}' dari board '{$sourceBoard?->name}' ke board '{$board->name}'",
                [
                    'card_id' => $card->id,
                    'card_title' => $card->title,
                    'from_board_id' => $sourceBoard?->id,
                    'from_board_name' => $sourceBoard?->name,
                    'to_board_id' => $board->id,
                    'to_board_name' => $board->name,
                ]
            );
        }

        // ========================================
        // MIRROR LINTAS DIVISI (dua arah, real-time)
        // ========================================
        // Setiap copy pindah ke board ber-type sama di campaign-nya sendiri.

        try {
            app(\App\Services\CrossDivisionMirrorService::class)
                ->propagateMove($card, $board, $request->user());
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION MOVE MIRROR ERROR', [
                'card_id' => $card->id,
                'message' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'message' => 'Card berhasil dipindahkan.',
        ]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $request->validate([
            'cards'         => 'required|array',
            'cards.*.id'    => 'required|uuid|distinct|exists:cards,id',
            'cards.*.order' => 'required|integer|min:0',
        ]);

        $orders = collect($request->cards)->pluck('order');

        if ($orders->duplicates()->isNotEmpty()) {
            return response()->json([
                'message' => 'Order tidak boleh duplikat.',
            ], 422);
        }

        $cardIds = collect($request->cards)->pluck('id');

        $cards = Card::with('board')->whereIn('id', $cardIds)->get()->keyBy('id');

        if (
            $cards->count() !== $cardIds->count()
            || $cards->pluck('board_id')->unique()->count() !== 1
        ) {
            return response()->json([
                'message' => 'Semua card harus berasal dari board yang sama.',
                'errors' => ['cards' => ['Daftar card lintas board tidak valid.']],
            ], 422);
        }

        // authorize batch (lebih efisien)
        foreach ($cards as $card) {
            $this->authorizeCard($card);
        }

        DB::transaction(function () use ($request, $cards) {

            foreach ($request->cards as $item) {

                if (!isset($cards[$item['id']])) {
                    continue;
                }

                $cards[$item['id']]->update([
                    'order' => $item['order'],
                ]);
            }
        });

        $firstCard = $cards->first();
        $board = $firstCard?->board;

        $boardId = $board?->id ?? $request->input('board_id');
        $boardName = $board?->name ?? $boardId;

        ActivityLogService::log(
            auth()->user(),
            'board',
            (string) $boardId,
            'reordered',
            "Merubah urutan card di board '{$boardName}'",
            ['board_id' => $boardId]
        );

        return response()->json([
            'message' => 'Card berhasil direorder.',
        ]);
    }

    public function destroy(Card $card): JsonResponse
    {
        $this->authorizeCard($card);

        if ($card->isOverdue()) {
            return response()->json([
                'message' => 'Card overdue tidak dapat dihapus.',
            ], 422);
        }

        // Hapus lintas divisi hanya oleh pemilik card asli (created_by),
        // admin, atau super admin — tidak bisa asal hapus.
        $mirror = app(\App\Services\CrossDivisionMirrorService::class);

        abort_unless(
            $mirror->canDeleteFamily(auth()->user(), $card),
            403,
            'Hanya pemilik card, Admin, atau Super Admin yang dapat menghapus card ini.'
        );

        $boardName = $card->board?->name;
        $boardId = $card->board_id;
        $campaignId = $card->board?->campaign_id;
        $workspaceId = $card->board?->campaign?->workspace_id;
        $familyIds = $card->familyIds();

        $mirror->deleteFamily($card, auth()->user());

        // Notifikasi assignment yang menunjuk ke card yang baru dihapus
        // (sumber maupun copy) ikut dibersihkan agar tidak menjadi link mati.
        try {
            foreach ($familyIds as $familyId) {
                Notification::query()
                    ->where('type', 'task_assigned')
                    ->where('data->card_id', $familyId)
                    ->delete();
            }
        } catch (\Throwable $e) {
            \Log::warning('DELETE FAMILY NOTIFICATIONS ERROR', [
                'card_id' => $card->id,
                'message' => $e->getMessage(),
            ]);
        }

        ActivityLogService::log(
            auth()->user(),
            'card',
            $card->familyRootId(),
            'deleted',

            "Menghapus card '{$card->title}' di board '{$boardName}'",
            [
                'card_id' => $card->familyRootId(),
                'board_id' => (string) $boardId,
                'campaign_id' => $campaignId,
                'workspace_id' => $workspaceId,
            ]
        );

        return response()->json([
            'message' => 'Card berhasil dihapus.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | ASSIGNEE
    |--------------------------------------------------------------------------
    */

    public function assign(Request $request, Card $card): JsonResponse
    {
        $this->authorizeCard($card);

        $validated = $request->validate([
            'user_id' => 'required|uuid|exists:users,id',
            'target_campaign_id' => 'nullable|uuid|exists:campaigns,id',
            'create_campaign' => 'nullable|boolean',
            'campaign_name' => 'nullable|string|max:255',
            'force_inbox' => 'nullable|boolean',
        ]);

        $userId = $validated['user_id'];
        $assignedUser = User::findOrFail($userId);

        abort_unless(
            $request->user()->canAssignCardMemberTo($assignedUser),
            403,
            'Hanya user yang terdaftar pada minimal satu division yang dapat di-assign.'
        );

        // ========================================
        // CEK SUDAH ASSIGNED?
        // ========================================

        $alreadyAssigned = $card->assignees()
            ->where('users.id', $userId)
            ->exists();

        if ($alreadyAssigned) {

            $card->load('assignees');

            return response()->json([
                'message' => 'Member sudah menjadi assignee.',
                'data'    => $card->assignees,
            ]);
        }

        DB::beginTransaction();

        try {

            // ========================================
            // ASSIGN TO CARD
            // ========================================

            $card->assignees()
                ->syncWithoutDetaching([
                    $userId,
                ]);

            // ========================================
            // AUTO JOIN CAMPAIGN
            // ========================================

            $campaign = $card->board->campaign;

            if ($campaign) {

                $campaign->members()
                    ->syncWithoutDetaching([
                        $userId,
                    ]);

                // ========================================
                // AUTO JOIN WORKSPACE
                // ========================================
                // Konsisten dengan CampaignController::addMember() --
                // tanpa ini, assignee bisa gagal buka workspace-nya
                // sendiri walau sudah legit terlibat di campaign ini.

                $campaign->workspace
                    ?->members()
                    ->syncWithoutDetaching([
                        $userId,
                    ]);
            }

            DB::commit();
        } catch (\Throwable $e) {

            DB::rollBack();

            \Log::error('CARD ASSIGN ERROR', [
                'card_id' => $card->id,
                'user_id' => $userId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Gagal melakukan assignment member.',
            ], 500);
        }

        // ========================================
        // RELOAD
        // ========================================

        $card->load([
            'assignees',
            'board.campaign',
        ]);

        // ========================================
        // EMAIL + NOTIFICATION
        // TIDAK BOLEH MENGGAGALKAN ASSIGNMENT
        // ========================================

        try {

            SendCardAssignedEmailJob::dispatch(
                $card->id,
                $assignedUser->id,
                $request->user()->id
            );

            $this->createAssignmentNotification(
                $card,
                $assignedUser,
                $request->user()
            );
        } catch (\Throwable $e) {

            \Log::error('ASSIGN EMAIL/NOTIFICATION ERROR', [
                'card_id' => $card->id,
                'user_id' => $assignedUser->id,
                'message' => $e->getMessage(),
            ]);
        }

        // ========================================
        // NOTIFIKASI + AUTO-JOIN ADMIN DIVISI ASAL
        // ========================================
        // Assignee lintas divisi: beri tahu admin divisi asal dan jadikan
        // mereka member campaign agar bisa memonitoring. Tidak boleh
        // menggagalkan assignment.

        if ($card->board?->campaign) {
            try {
                app(\App\Services\DivisionAdminNotifier::class)->notifyAndJoin(
                    $card->board->campaign,
                    [$assignedUser->id],
                    (string) $request->user()->id,
                    ['type' => 'card.cross_division_assigned', 'card' => $card]
                );
            } catch (\Throwable $e) {
                \Log::warning('DIVISION ADMIN NOTIFY (CARD ASSIGN) ERROR', [
                    'card_id' => $card->id,
                    'user_id' => $assignedUser->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        // ========================================
        // ACTIVITY LOG
        // ========================================

        ActivityLogService::log(
            $request->user(),
            'card',
            (string) $card->id,
            'member_assigned',
            "Menambahkan member '{$assignedUser->name}' ke card '{$card->title}' di board '{$card->board->name}'",
            [
                'card_id' => $card->id,
                'assigned_user_id' => $assignedUser->id,
                'member_name' => $assignedUser->name,
            ]
        );

        // ========================================
        // MIRROR LINTAS DIVISI
        // ========================================
        // Assignee beda division otomatis mendapat copy fisik di division-nya
        // (campaign miliknya bila cocok nama / pilihan pengassign, atau
        // Inbox). Destinasi dikembalikan agar frontend bisa memberi tahu
        // user. Kegagalan mirror tidak menggagalkan assignment.

        $copyCampaign = null;

        try {
            $mirror = app(\App\Services\CrossDivisionMirrorService::class);
            $copy = $mirror->ensureMirror(
                $card,
                $assignedUser,
                $request->user(),
                $validated['target_campaign_id'] ?? null,
                (bool) ($validated['create_campaign'] ?? false),
                $validated['campaign_name'] ?? null,
                (bool) ($validated['force_inbox'] ?? false)
            );
            $mirror->syncAssigneesToFamily($card, $request->user());

            if ($copy) {
                $copy->loadMissing('board.campaign.workspace.division');
                $copyCampaign = $copy->board?->campaign ? [
                    'id' => $copy->board->campaign->id,
                    'name' => $copy->board->campaign->name,
                    'is_inbox' => $copy->board->campaign->name === \App\Services\CrossDivisionMirrorService::INBOX_CAMPAIGN_NAME,
                    'workspace_id' => $copy->board->campaign->workspace_id,
                    'workspace_name' => $copy->board->campaign->workspace?->name,
                ] : null;

                // Perkaya notifikasi assignment dengan destinasi copy.
                try {
                    $notification = Notification::query()
                        ->where('user_id', $assignedUser->id)
                        ->where('type', 'task_assigned')
                        ->where('data->card_id', $card->id)
                        ->latest()
                        ->first();

                    $notification?->update([
                        'data' => array_merge($notification->data ?? [], [
                            'copy_card_id' => $copy->id,
                            'copy_campaign_id' => $copyCampaign['id'] ?? null,
                            'copy_campaign_name' => $copyCampaign['name'] ?? null,
                        ]),
                    ]);
                } catch (\Throwable $e) {
                    \Log::warning('MIRROR NOTIFICATION ENRICH ERROR', [
                        'card_id' => $card->id,
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) {
            throw $e;
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION MIRROR ERROR', [
                'card_id' => $card->id,
                'user_id' => $assignedUser->id,
                'message' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'message' => 'Member berhasil di-assign.',
            'data'    => $card->assignees,
            'copy_campaign' => $copyCampaign,
        ]);
    }

    public function unassign(
        Card $card,
        User $user
    ): JsonResponse {

        $this->authorizeCard($card);

        // ========================================
        // CEK MEMBER MEMANG ASSIGNEE
        // ========================================

        $isAssigned = $card->assignees()
            ->where('users.id', $user->id)
            ->exists();

        if (!$isAssigned) {

            $card->load('assignees');

            return response()->json([
                'message' => 'User bukan assignee pada card ini.',
                'data'    => $card->assignees,
            ]);
        }

        DB::beginTransaction();

        try {

            // ========================================
            // REMOVE ASSIGNEE
            // ========================================

            $card->assignees()
                ->detach($user->id);

            DB::commit();
        } catch (\Throwable $e) {

            DB::rollBack();

            \Log::error('CARD UNASSIGN ERROR', [
                'card_id' => $card->id,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Gagal menghapus assignee.',
            ], 500);
        }

        // ========================================
        // OPTIONAL
        // HAPUS NOTIFIKASI ASSIGNMENT
        // ========================================

        try {

            Notification::query()
                ->where('user_id', $user->id)
                ->where('type', 'task_assigned')
                ->where('data->card_id', $card->id)
                ->delete();
        } catch (\Throwable $e) {

            \Log::warning('DELETE ASSIGN NOTIFICATION ERROR', [
                'card_id' => $card->id,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
            ]);
        }

        // ========================================
        // RELOAD
        // ========================================

        $card->load([
            'assignees',
        ]);

        // ========================================
        // MIRROR LINTAS DIVISI
        // ========================================
        // Copy di division user yang di-unassign ikut dibersihkan (dihapus
        // bila tak lagi punya assignee), log tetap tersimpan di history.

        try {
            app(\App\Services\CrossDivisionMirrorService::class)
                ->handleUnassign($card, $user, auth()->user());
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION UNASSIGN MIRROR ERROR', [
                'card_id' => $card->id,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
            ]);
        }

        // ========================================
        // ACTIVITY LOG
        // ========================================

        ActivityLogService::log(
            auth()->user(),
            'card',
            (string) $card->id,
            'member_unassigned',
            "Menghapus member '{$user->name}' dari card '{$card->title}' di board '{$card->board->name}'",
            [
                'card_id' => $card->id,
                'unassigned_user_id' => $user->id,
                'member_name' => $user->name,
            ]
        );

        return response()->json([
            'message' => 'Member berhasil di-unassign.',
            'data'    => $card->assignees,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | LABEL
    |--------------------------------------------------------------------------
    */



    /*
    |--------------------------------------------------------------------------
    | ATTACHMENT
    |--------------------------------------------------------------------------
    */

    public function attachments(
        Card $card
    ): JsonResponse {
        $this->authorizeCard($card);

        // Eager-load the full hierarchy so each attachment carries its
        // Workspace / Campaign / Board (nested under attachment->card->...).
        // Eloquent only serializes relations that were actually loaded, so
        // without this, those keys were simply absent from the response.
        $attachments = $card
            ->attachments()
            ->with(['card.board.campaign.workspace', 'uploader', 'qcBy'])
            ->latest()
            ->get();

        $archivedAttachments = CardAttachment::query()
            ->where('card_id', $card->id)
            ->whereNotNull('archived_at')
            ->with(['uploader', 'archiver', 'replacement'])
            ->orderByDesc('archived_at')
            ->get()
            ->map(fn (CardAttachment $attachment) => array_merge(
                $attachment->toArray(),
                ['can_restore' => $attachment->replacement === null]
            ));

        return response()->json([
            'data' => $attachments,
            'archived' => $archivedAttachments,
        ]);
    }

    public function addAttachment(
        Request $request,
        Card $card
    ): JsonResponse {
        $this->authorizeCard($card);
        $validated = $request->validate([
            'type' => 'required|in:file,link',

            'quantity' => 'nullable|integer|min:0',

            'result_description' => 'nullable|string|max:255|exists:result_description_templates,name',

            'replaces_attachment_id' => [
                'nullable',
                'uuid',
                'exists:card_attachments,id',
            ],

            'link_url' => [
                'required_if:type,link',
                'nullable',
                'url',
            ],

            'file' => [
                'required_if:type,file',
                'nullable',
                'file',
                'mimes:'.self::ATTACHMENT_ALLOWED_EXTENSIONS,
                'max:'.self::ATTACHMENT_MAX_SIZE_KB,
            ],
        ]);


        $replacedAttachment = null;
        if (!empty($validated['replaces_attachment_id'])) {
            $replacedAttachment = CardAttachment::query()
                ->whereKey($validated['replaces_attachment_id'])
                ->where('card_id', $card->id)
                ->whereDoesntHave('replacement')
                ->first();

            if (!$replacedAttachment) {
                return response()->json([
                    'message' => 'Versi sebelumnya tidak ditemukan atau sudah memiliki pengganti.',
                    'errors' => ['replaces_attachment_id' => ['Pilih versi dari card ini yang belum memiliki pengganti.']],
                ], 422);
            }
        }

        // Tanpa replaces_attachment_id, setiap upload adalah hasil aktif
        // baru. Attachment aktif lain tetap dipertahankan sampai user
        // memindahkannya ke arsip melalui aksi archiveAttachment().
        $data = [
            'card_id'         => $card->id,
            'replaces_attachment_id' => $replacedAttachment?->id,
            'version'         => $replacedAttachment ? $replacedAttachment->version + 1 : 1,
            'uploaded_by'     => auth()->id(),
            'attachment_type' => $validated['type'],
            'quantity'        => $validated['quantity'] ?? null,
            'result_description' => $validated['result_description'] ?? null,

        ];

        if ($request->input('type') === 'file') {
            $file = $request->file('file');

            if (!$file) {
                return response()->json([
                    'message' => 'File tidak ditemukan.',
                ], 422);
            }

            $path = $file->store(
                'attachments',
                'public'
            );

            $data['file_name'] = $file->getClientOriginalName();
            $data['file_path'] = $path;
            $data['file_type'] = $file->getMimeType();
            $data['file_size'] = $file->getSize();
        } else {
            $data['link_url'] = $request->input('link_url');
        }

        $attachment = DB::transaction(function () use ($data, $replacedAttachment) {
            if ($replacedAttachment && !$replacedAttachment->archived_at) {
                $replacedAttachment->update([
                    'archived_at' => now(),
                    'archived_by' => auth()->id(),
                ]);
            }

            return CardAttachment::create($data);
        });


        ActivityLogService::log(
            $request->user(),
            'card_attachment',
            (string) $attachment->id,
            'created',
            $replacedAttachment
                ? "Mengunggah versi {$attachment->version} sebagai pengganti di card '{$card->title}'"
                : "Menambahkan attachment '{$attachment->file_name}' di card '{$card->title}' di board '{$card->board->name}'",
            [
                'card_id' => $card->id,
                'attachment_id' => $attachment->id,
                'attachment_name' => $attachment->file_name ?: $attachment->link_url,
                'replaces_attachment_id' => $replacedAttachment?->id,
                'version' => $attachment->version,
            ]
        );

        // Sama seperti attachments(): load hierarchy-nya supaya response
        // dari create ini juga langsung punya workspace/campaign/board,
        // kalau FE memakai hasil ini langsung (bukan fetch ulang list).
        $attachment->load('card.board.campaign.workspace');

        try {
            app(\App\Services\CrossDivisionMirrorService::class)->syncAttachmentCreated($attachment, auth()->user());
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION ATTACHMENT MIRROR ERROR', ['attachment_id' => $attachment->id, 'message' => $e->getMessage()]);
        }

        return response()->json([
            'message' => 'Attachment berhasil ditambahkan.',
            'data'    => $attachment,
        ], 201);
    }

    public function archiveAttachment(Request $request, CardAttachment $attachment): JsonResponse
    {
        $card = Card::findOrFail($attachment->card_id);
        $this->authorizeCard($card);

        if ($attachment->archived_at) {
            return response()->json([
                'message' => 'File sudah berada di riwayat arsip.',
                'data' => $attachment,
            ]);
        }

        $attachment->update([
            'archived_at' => now(),
            'archived_by' => $request->user()->id,
        ]);

        ActivityLogService::log(
            $request->user(),
            'card_attachment',
            (string) $attachment->id,
            'archived_for_revision',
            "Memindahkan attachment '{$attachment->file_name}' ke arsip revisi di card '{$card->title}'",
            [
                'card_id' => $card->id,
                'attachment_id' => $attachment->id,
                'version' => $attachment->version,
            ]
        );

        return response()->json([
            'message' => 'File dipindahkan ke riwayat arsip.',
            'data' => $attachment->fresh(),
        ]);
    }

    public function restoreAttachment(Request $request, CardAttachment $attachment): JsonResponse
    {
        $card = Card::findOrFail($attachment->card_id);
        $this->authorizeCard($card);

        if (!$attachment->archived_at) {
            return response()->json([
                'message' => 'File ini sudah menjadi hasil aktif.',
                'data' => $attachment,
            ]);
        }

        if ($attachment->replacement()->exists()) {
            return response()->json([
                'message' => 'Versi ini tidak dapat dipulihkan karena sudah memiliki pengganti.',
            ], 422);
        }

        $attachment->update([
            'archived_at' => null,
            'archived_by' => null,
        ]);

        ActivityLogService::log(
            $request->user(),
            'card_attachment',
            (string) $attachment->id,
            'restored_from_archive',
            "Memulihkan attachment '{$attachment->file_name}' dari arsip di card '{$card->title}'",
            [
                'card_id' => $card->id,
                'attachment_id' => $attachment->id,
                'version' => $attachment->version,
            ]
        );

        return response()->json([
            'message' => 'File berhasil dipulihkan sebagai hasil aktif.',
            'data' => $attachment->fresh(),
        ]);
    }

    public function removeAttachment(
        Request $request,
        CardAttachment $attachment
    ): JsonResponse {
        $card = Card::findOrFail($attachment->card_id);
        $this->authorizeCard($card);

        // Simpan nama file sebelum record-nya dihapus.
        $fileName = $attachment->file_name;
        $attachment->loadMissing('card');

        try {
            app(\App\Services\CrossDivisionMirrorService::class)->syncAttachmentDeleted($attachment, auth()->user());
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION ATTACHMENT MIRROR ERROR', ['attachment_id' => $attachment->id, 'message' => $e->getMessage()]);
        }

        // File fisik dipakai bersama copy mirror (file_path yang sama), jadi
        // hanya hapus dari storage bila tidak ada family lain yang memakai.
        $familyIds = $attachment->card ? $attachment->card->familyIds() : [$attachment->card_id];
        $sharedInFamily = CardAttachment::query()
            ->where('id', '!=', $attachment->id)
            ->whereIn('card_id', $familyIds)
            ->where('file_path', $attachment->file_path)
            ->exists();

        if (
            ! $sharedInFamily &&
            $attachment->file_path &&
            Storage::disk('public')->exists(
                $attachment->file_path
            )
        ) {
            Storage::disk('public')->delete(
                $attachment->file_path
            );
        }

        $attachment->delete();

        ActivityLogService::log(
            $request->user(),
            'card_attachment',
            (string) $attachment->id,
            'deleted',
            "Menghapus attachment '{$fileName}' di card '{$card->title}' di board '{$card->board->name}'",
            [
                'card_id' => $card->id,
                'attachment_id' => $attachment->id,
                'attachment_name' => $fileName,
            ]
        );
        return response()->json([
            'message' => 'Attachment berhasil dihapus.',
        ]);
    }

    public function download(
        Request $request,
        CardAttachment $attachment
    ) {
        $card = Card::findOrFail($attachment->card_id);
        $this->authorizeCard($card);

        if ($attachment->isDownloadLocked()) {
            return $this->downloadLockedResponse($request);
        }

        if (!$attachment->file_path) {
            return response()->json([
                'message' => 'File tidak ditemukan.',
            ], 404);
        }

        if (
            !Storage::disk('public')->exists(
                $attachment->file_path
            )
        ) {
            return response()->json([
                'message' => 'File tidak tersedia.',
            ], 404);
        }

        ActivityLogService::log(
            auth()->user(),

            'card_attachment',
            (string) $attachment->id,
            'downloaded',
            "Mengunduh attachment di card '{$card->title}' di board '{$card->board->name}'"
        );
        return Storage::disk('public')->download(
            $attachment->file_path,
            $attachment->file_name
        );
    }

    private function downloadLockedResponse(Request $request): JsonResponse|RedirectResponse
    {
        if (! $request->expectsJson()) {
            $frontendUrl = rtrim(
                (string) config('app.frontend_url', config('app.url')),
                '/'
            );

            return redirect($frontendUrl.'/file-locked');
        }

        return response()->json([
            'message' => 'File PDF lebih dari 1 bulan tidak dapat dibuka.',
            'code' => 'attachment_download_locked',
        ], 403);
    }

    /**
     * Download an attachment through a signed link embedded in an export.
     */
    public function downloadSigned(Request $request, CardAttachment $attachment)
    {
        if ($attachment->archived_at) {
            return response()->json([
                'message' => 'Versi arsip tidak dapat diunduh. Gunakan hasil aktif terbaru.',
            ], 422);
        }

        if ($attachment->isDownloadLocked()) {
            return $this->downloadLockedResponse($request);
        }

        if (
            ! $attachment->file_path
            || ! Storage::disk('public')->exists($attachment->file_path)
        ) {
            return response()->json(['message' => 'File tidak tersedia.'], 404);
        }

        ActivityLogService::log(
            null,
            'card_attachment',
            (string) $attachment->id,
            'downloaded',
            "Mengunduh attachment '{$attachment->file_name}' lewat tautan laporan.",
            ['source' => 'report_signed_link']
        );

        return Storage::disk('public')->download(
            $attachment->file_path,
            $attachment->file_name
        );
    }

    /*
    |--------------------------------------------------------------------------
    | COMMENT
    |--------------------------------------------------------------------------
    */
    public function comments(Card $card): JsonResponse
    {
        $this->authorizeCard($card);

        $comments = $card
            ->comments()
            ->with([
                'user',
                'replies.user',
            ])
            ->latest()
            ->get();

        return response()->json([
            'data' => $comments,
        ]);
    }

    public function addComment(
        Request $request,
        Card $card
    ): JsonResponse {
        $this->authorizeCard($card);

        $validated = $request->validate([
            'content'   => 'required|string',
            'parent_id' => [
                'nullable',
                'uuid',
                Rule::exists('card_comments', 'id')->where('card_id', $card->id),
            ],
        ]);

        $comment = CardComment::create([
            'card_id'   => $card->id,
            'user_id'   => auth()->id(),
            'parent_id' => $validated['parent_id'] ?? null,
            'content'   => $validated['content'],
        ]);

        $comment->load('user');

        ActivityLogService::log(
            auth()->user(),

            'card_comment',
            (string) $comment->id,
            'created',
            "Menambahkan komentar di card '{$card->title}'",
            [
                'card_id' => $card->id,
                'comment_id' => $comment->id,
                'comment_preview' => Str::limit($comment->content, 80),
            ]
        );

        try {
            app(\App\Services\CrossDivisionMirrorService::class)->syncCommentCreated($comment, auth()->user());
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION COMMENT MIRROR ERROR', ['comment_id' => $comment->id, 'message' => $e->getMessage()]);
        }

        return response()->json([
            'message' => 'Komentar berhasil ditambahkan.',
            'data'    => $comment,
        ], 201);
    }

    public function updateComment(
        Request $request,
        CardComment $comment
    ): JsonResponse {
        $card = Card::findOrFail($comment->card_id);
        $this->authorizeCard($card);
        abort_unless(
            $comment->user_id === $request->user()->id || $request->user()->isSuperAdmin(),
            403,
            'Anda hanya dapat mengubah komentar sendiri.'
        );

        $validated = $request->validate([
            'content' => 'required|string',
        ]);

        $comment->update([
            'content' => $validated['content'],
        ]);

        $comment->load('user');

        ActivityLogService::log(
            auth()->user(),

            'card_comment',
            (string) $comment->id,
            'updated',
            "Memperbarui komentar di card '{$card->title}'",
            [
                'card_id' => $card->id,
                'comment_id' => $comment->id,
                'comment_preview' => Str::limit($comment->content, 80),
            ]
        );

        try {
            app(\App\Services\CrossDivisionMirrorService::class)->syncCommentUpdated($comment, auth()->user());
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION COMMENT MIRROR ERROR', ['comment_id' => $comment->id, 'message' => $e->getMessage()]);
        }

        return response()->json([
            'message' => 'Komentar berhasil diupdate.',
            'data'    => $comment,
        ]);
    }

    public function deleteComment(
        CardComment $comment
    ): JsonResponse {
        $card = Card::findOrFail($comment->card_id);
        $this->authorizeCard($card);
        abort_unless(
            $comment->user_id === auth()->id() || auth()->user()->isSuperAdmin(),
            403,
            'Anda hanya dapat menghapus komentar sendiri.'
        );

        $comment->loadMissing('card');

        try {
            app(\App\Services\CrossDivisionMirrorService::class)->syncCommentDeleted($comment, auth()->user());
        } catch (\Throwable $e) {
            \Log::warning('CROSS DIVISION COMMENT MIRROR ERROR', ['comment_id' => $comment->id, 'message' => $e->getMessage()]);
        }

        $comment->delete();

        ActivityLogService::log(
            auth()->user(),

            'card_comment',
            (string) $comment->id,
            'deleted',
            "Menghapus komentar di card '{$card->title}'",
            [
                'card_id' => $card->id,
                'comment_id' => $comment->id,
                'comment_preview' => Str::limit($comment->content, 80),
            ]
        );

        return response()->json([
            'message' => 'Komentar berhasil dihapus.',
        ]);
    }

    public function qc(Request $request, CardAttachment $attachment): JsonResponse
    {
        $card = Card::findOrFail($attachment->card_id);
        $this->authorizeCard($card);

        $validated = $request->validate([
            'qc_quantity' => 'nullable|integer|min:0',
            'qc_note'     => 'nullable|string|max:255',
        ]);

        $attachment->update([
            'qc_quantity' => $validated['qc_quantity'] ?? null,
            'qc_note'     => $validated['qc_note'] ?? null,
            'qc_by'       => auth()->id(),
            'qc_at'       => now(),
        ]);

        ActivityLogService::log(
            auth()->user(),
            'card_attachment',
            (string) $attachment->id,
            'qc_updated',
            "Melakukan QC pada attachment '{$attachment->file_name}' di card '{$card->title}' di board '{$card->board->name}'",
            [
                'card_id' => $card->id,
                'attachment_id' => $attachment->id,
                'attachment_name' => $attachment->file_name,
                'qc_quantity' => $attachment->qc_quantity,
                'qc_note' => $attachment->qc_note,
            ]
        );

        $attachment->load('card.board.campaign.workspace');

        return response()->json([
            'message' => 'QC berhasil diperbarui.',
            'data'    => $attachment,
        ]);
    }
}
