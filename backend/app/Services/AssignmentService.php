<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Campaign;
use App\Models\Card;
use App\Models\FormSubmission;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssignmentService
{
    public function __construct(
        private ReferenceCodeService $referenceCodes
    ) {
    }

    public function createFromSubmission(
        FormSubmission $submission,
        array $data
    ): Assignment {

        return DB::transaction(function () use ($submission, $data) {

            /*
            |------------------------------------------
            | 1. VALIDASI SUBMISSION
            |------------------------------------------
            */
            if ($submission->isAssigned()) {
                throw ValidationException::withMessages([
                    'submission' => 'Submission sudah pernah ditugaskan'
                ]);
            }

            /*
            |------------------------------------------
            | 2. WORKSPACE
            |------------------------------------------
            */
            $workspace = Workspace::findOrFail($data['workspace_id']);

            /*
            |------------------------------------------
            | 3. CAMPAIGN VALIDATION
            |------------------------------------------
            */
            $campaignQuery = Campaign::query()
                ->where('id', $data['campaign_id']);

            if (!auth()->user()?->hasRole('super_admin')) {
                $campaignQuery->where('workspace_id', $workspace->id);
            }

            $campaign = $campaignQuery->first();

            if (!$campaign) {
                throw ValidationException::withMessages([
                    'campaign_id' => 'Campaign tidak valid untuk workspace ini'
                ]);
            }

            /*
            |------------------------------------------
            | 4. BOARD VALIDATION
            |------------------------------------------
            */
            $board = $campaign->boards()
                ->where('type', 'request')
                ->first();

            if (!$board) {
                throw ValidationException::withMessages([
                    'board' => 'Board request tidak ditemukan'
                ]);
            }

            /*
            |------------------------------------------
            | 5. ASSIGNMENT NUMBER
            |------------------------------------------
            */
            $assignmentNumber = $this->generateAssignmentNumber(
                $workspace,
                $submission
            );

            /*
            |------------------------------------------
            | 6. ORDER CARD
            |------------------------------------------
            | NOTE: PostgreSQL tidak mengizinkan `FOR UPDATE` dibarengi
            | fungsi agregat (max/count/sum/dst) dalam satu query — beda
            | dengan MySQL yang tetap meloloskannya. Dipakai
            | `orderByDesc()->value()` (bukan agregat) untuk hasil yang
            | sama persis ("order" tertinggi saat ini di board itu),
            | tapi tetap boleh dibarengi lockForUpdate().
            */
            $nextOrder = (Card::where('board_id', $board->id)
                ->lockForUpdate()
                ->orderByDesc('order')
                ->value('order')) ?? 0;

            $nextOrder++;

            /*
            |------------------------------------------
            | 7. CREATE ASSIGNMENT
            |------------------------------------------
            */
            $assignment = Assignment::create([
                'submission_id'     => $submission->id,
                'workspace_id'      => $workspace->id,
                'campaign_id'       => $campaign->id,
                'board_id'          => $board->id,
                'assignment_number' => $assignmentNumber,
                'assigned_by'       => $data['assigned_by'] ?? null,
                'coordinator_id'    => $data['coordinator_id'] ?? null,
                'designer_id'       => $data['designer_id'] ?? null,
                'assigned_date'     => now(),
                'deadline'          => $data['deadline'] ?? null,
                'estimated_hours'   => $data['estimated_hours'] ?? null,
                'priority'          => $data['priority'] ?? 'medium',
                'status'            => 'assigned',
                'notes'             => $data['notes'] ?? null,
            ]);

            /*
            |------------------------------------------
            | 8. CREATE CARD
            |------------------------------------------
            */
            $cardDescription = $this->buildSubmissionDescription(
                $submission,
                $data['notes'] ?? null
            );
            $card = Card::create([
                'board_id'        => $board->id,
                'campaign_id'     => $campaign->id,
                'created_by'      => $data['assigned_by'] ?? null,
                'title'           => $assignmentNumber . ' - ' . ($submission->form->name ?? 'Request'),
                'description'     => $cardDescription,
                'source_type'     => 'form',
                'submission_id'   => $submission->id,
                'assignment_id'   => $assignment->id,
                'priority'        => $data['priority'] ?? 'medium',
                'due_date'        => $data['deadline'] ?? null,
                'order'           => $nextOrder,
            ]);

            /*
            |------------------------------------------
            | 9. BRIEF ATTACHMENTS (ROBUST FIX)
            |------------------------------------------
            */

            $raw = $submission->data;

            if (is_string($raw)) {
                $raw = json_decode($raw, true);
            }

            $submissionData = is_array($raw) ? $raw : [];

            $files = [];

            foreach ($submissionData as $key => $value) {

                if (!is_string($value)) {
                    continue;
                }

                $extension = strtolower(pathinfo($value, PATHINFO_EXTENSION));

                if (in_array($extension, [
                    'jpg',
                    'jpeg',
                    'png',
                    'gif',
                    'webp',
                    'pdf',
                    'doc',
                    'docx',
                    'xls',
                    'xlsx',
                    'ppt',
                    'pptx',
                    'zip',
                    'rar'
                ])) {

                    $files[] = [
                        'field' => $key,
                        'path'  => $value,
                        'type'  => $extension,
                    ];
                }
            }

            foreach ($files as $file) {

                if (!empty($file['path'])) {

                    $card->briefAttachments()->create([
                        'uploaded_by'     => $data['assigned_by'] ?? null,
                        'file_name'       => basename($file['path']),
                        'file_path'       => $file['path'],
                        'file_type'       => $file['type'],
                        'file_size'       => null,
                        'link_url'        => null,
                        'attachment_type' => 'file', // FIX ENUM CONSISTENT
                    ]);
                }
            }

            /*
            |------------------------------------------
            | 10. LINK CARD
            |------------------------------------------
            */
            $assignment->update([
                'card_id' => $card->id
            ]);

            /*
            |------------------------------------------
            | 11. ASSIGN DESIGNER
            |------------------------------------------
            */
            if (!empty($data['designer_id'])) {

                $card->assignees()->syncWithoutDetaching([
                    $data['designer_id']
                ]);

                $campaign->members()->syncWithoutDetaching([
                    $data['designer_id']
                ]);
            }

            /*
            |------------------------------------------
            | 12. UPDATE SUBMISSION
            |------------------------------------------
            */
            $submission->update([
                'status' => 'forwarded'
            ]);

            /*
            |------------------------------------------
            | 13. RETURN (FIX EAGER LOAD PENTING)
            |------------------------------------------
            */
            return $assignment->load([
                'workspace',
                'campaign',
                'board',
                'designer',
                'coordinator',
                'submission',
                'card.briefAttachments' // ?? WAJIB
            ]);
        });
    }

    /*
    |------------------------------------------
    | GENERATE NUMBER
    |------------------------------------------
    */
    protected function generateAssignmentNumber(
        Workspace $workspace,
        FormSubmission $submission
    ): string {
        $workspace->loadMissing('division');
        $form = $submission->form;

        $divisionCode = $this->referenceCodes->normalize(
            $workspace->division?->code,
            $workspace->division?->name,
            'DIV'
        );
        $workspaceCode = $this->referenceCodes->normalize(
            $workspace->code,
            $workspace->name,
            'WS'
        );
        $formCode = $this->referenceCodes->normalize(
            $form?->code,
            $form?->name,
            'FORM'
        );

        $period = now()->format('Ym');
        $sequence = $this->nextAssignmentSequence(
            (string) $workspace->id,
            (string) $submission->form_id,
            $period
        );

        return sprintf(
            '%s-%s-%s-%s-%04d',
            $divisionCode,
            $workspaceCode,
            $formCode,
            $period,
            $sequence
        );
    }

    /**
     * Nomor urut disimpan di tabel counter dan dikunci per
     * workspace + form + bulan agar tidak duplikat saat concurrent.
     */
    protected function nextAssignmentSequence(
        string $workspaceId,
        string $formId,
        string $period
    ): int {
        $now = now();

        DB::table('assignment_sequences')->insertOrIgnore([
            'workspace_id' => $workspaceId,
            'form_id' => $formId,
            'period' => $period,
            'last_number' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $counter = DB::table('assignment_sequences')
            ->where('workspace_id', $workspaceId)
            ->where('form_id', $formId)
            ->where('period', $period)
            ->lockForUpdate()
            ->first();

        if (! $counter) {
            throw new \RuntimeException(
                'Assignment sequence counter tidak dapat dikunci.'
            );
        }

        $nextNumber = ((int) $counter->last_number) + 1;

        DB::table('assignment_sequences')
            ->where('id', $counter->id)
            ->update([
                'last_number' => $nextNumber,
                'updated_at' => $now,
            ]);

        return $nextNumber;
    }

    protected function buildSubmissionDescription(
        FormSubmission $submission,
        ?string $notes = null
    ): string {

        $description = '';

        if (!empty($notes)) {
            $description .= "## Catatan Assignment\n";
            $description .= $notes . "\n\n";
        }

        $form = $submission->form;

        if (!$form) {
            return trim($description);
        }

        $fields = $form->fields()
            ->orderBy('order')
            ->get();

        $description .= "## Brief Form\n\n";

        foreach ($fields as $field) {

            $value = $submission->data[$field->name] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            // Skip upload/file field
            if (
                in_array(
                    strtolower($field->type),
                    ['file', 'image', 'attachment', 'upload']
                )
            ) {
                continue;
            }

if (is_array($value)) {
    $value = collect($value)
        ->map(function ($item) {
            return is_array($item)
                ? json_encode($item)
                : $item;
        })
        ->implode(', ');
}

            $description .= "{$field->label}\n";
            $description .= "{$value}\n\n";
        }


$description = trim($description);

return $description !== ''
    ? $description
    : 'Generated from submission #' . $submission->id;
    }
}
