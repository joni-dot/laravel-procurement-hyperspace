<?php

namespace App\Modules\Srm\Http\Controllers\Suppliers;

use App\Audit\AuditEntry;
use App\Audit\AuditTrail;
use App\Http\Controllers\Controller;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every recorded change to a contract, its documents and comments (README "Audit log"), for those who may see
 * contract details, like the contract's own page.
 */
class ShowContractHistoryController extends Controller
{
    public function __invoke(Request $request, Supplier $supplier, Contract $contract, AuditTrail $auditTrail): Response
    {
        return Inertia::render('srm/suppliers/contracts/History', [
            'supplier' => $supplier->only(['id', 'name']),
            'contract' => $contract->only(['id', 'title']),
            'history' => $auditTrail->page(AuditEntry::query()
                ->visibleTo($request->user())
                ->where('audit_entries.contract_id', $contract->id), $request),
        ]);
    }
}
