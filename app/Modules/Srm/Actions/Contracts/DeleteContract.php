<?php

namespace App\Modules\Srm\Actions\Contracts;

use App\Audit\AuditDefinition;
use App\Audit\AuditLog;
use App\Files\Uploads;
use App\Modules\Srm\Models\Comment;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Document;
use Illuminate\Support\Facades\DB;

class DeleteContract
{
    public function __construct(private readonly AuditLog $auditLog) {}

    public function handle(Contract $contract): void
    {
        $documents = $contract->documents()->get();
        $comments = $contract->comments()->get();
        $filePaths = $documents->pluck('file_path')->all();

        DB::transaction(function () use ($contract, $documents, $comments): void {
            // The database deletes the contract's documents and comments with it, without model events, so their
            // deletions are recorded here: the contract's history shows each one.
            $this->auditLog->recordMany(array_values($documents->concat($comments)
                ->map(fn (Document|Comment $record) => $this->deletion($record))
                ->all()));

            $contract->delete();
        });

        // The contract and its documents are already deleted, so a storage outage must not fail the
        // request; rescue() reports it, and files left behind are harmless: nothing links to them.
        rescue(fn () => Uploads::disk()->delete($filePaths));
    }

    /**
     * @return array{definition: AuditDefinition<*>, event: string, subject_id: int, context: array<string, int|null>, label: string|null}
     */
    private function deletion(Document|Comment $record): array
    {
        $definition = $record::auditDefinition();

        return [
            'definition' => $definition,
            'event' => 'deleted',
            'subject_id' => $record->id,
            'context' => $definition->contextOf($record),
            'label' => $definition->labelOf($record),
        ];
    }
}
