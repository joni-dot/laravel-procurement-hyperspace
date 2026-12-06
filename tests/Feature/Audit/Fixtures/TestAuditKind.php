<?php

namespace Tests\Feature\Audit\Fixtures;

use App\Audit\AuditDefinition;
use App\Audit\AuditEntry;
use App\Audit\AuditKind;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Two made-up subject types: things anyone may see, people only admins may see.
 */
class TestAuditKind implements AuditKind
{
    public static function things(): AuditDefinition
    {
        return AuditDefinition::standalone('test.thing', 'Thing')
            ->text('title', 'Title')
            ->number('amount', 'Amount')
            ->money('price', 'Price')
            ->boolean('urgent', 'Urgent')
            ->date('due_on', 'Due')
            ->dateTime('done_at', 'Done')
            ->enum('role', 'Role', Role::class)
            ->member('owner_id', 'Owner')
            ->reference('parent_id', 'Parent', fn (array $ids) => array_intersect_key([1 => 'Parent one'], array_flip($ids)))
            ->list('tags', 'Tags')
            ->private('note', 'Note');
    }

    public static function people(): AuditDefinition
    {
        return AuditDefinition::standalone('test.person', 'Person')
            ->private('email', 'Email')
            ->liveLabels(fn (array $ids) => array_intersect_key([1 => 'Person one'], array_flip($ids)));
    }

    public function definitions(): array
    {
        return [self::things(), self::people()];
    }

    public function onlyVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->where('subject_type', 'test.thing');
        }
    }

    public function urls(Collection $entries): array
    {
        return $entries->mapWithKeys(fn (AuditEntry $entry) => [$entry->id => $this->urlOf($entry)])->all();
    }

    private function urlOf(AuditEntry $entry): ?string
    {
        return $entry->subject_type === 'test.thing' ? "/things/{$entry->subject_id}" : null;
    }
}
