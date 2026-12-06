<?php

namespace App\Api;

use App\Models\ApiClient;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Collection;

/**
 * The records an API scope is limited to, picked by an admin for each client, such as the projects a
 * client may read. The module that owns the records stores the choice; Core shows it on the API clients
 * page and records changes to it in the client's audit entry. A client reads none until some are picked.
 */
interface ApiScopeRecords
{
    /** The form field and the audit list the choice is kept under, such as "projects". */
    public function key(): string;

    /** What the records are called, such as "Projects". */
    public function label(): string;

    /**
     * Every record of the open company an admin can pick, in the order to show them.
     *
     * @return list<array{id: int, label: string}>
     */
    public function options(): array;

    /**
     * The records picked for each client, in one query however many clients there are.
     *
     * @param  Collection<int, ApiClient>  $clients
     * @return array<string, list<int>> record ids by client id, ascending
     */
    public function chosenFor(Collection $clients): array;

    /**
     * Rules for one picked id: it must be a record of the open company.
     *
     * @return list<ValidationRule|string>
     */
    public function rules(): array;

    /**
     * The records' names as the audit log keeps them.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    public function labels(array $ids): array;

    /**
     * Makes these records the client's whole choice. Called by Core inside its save, which records the change.
     *
     * @param  list<int>  $ids  validated with rules()
     */
    public function replace(ApiClient $client, array $ids): void;
}
