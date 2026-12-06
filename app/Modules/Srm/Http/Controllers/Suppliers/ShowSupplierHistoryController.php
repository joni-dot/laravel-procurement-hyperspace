<?php

namespace App\Modules\Srm\Http\Controllers\Suppliers;

use App\Audit\AuditEntry;
use App\Audit\AuditTrail;
use App\Http\Controllers\Controller;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every recorded change to a supplier and what belongs to it (README "Audit log"), for everyone who may see the
 * supplier, archived ones too. Contract and spend changes only reach those who may see them (SupplierAuditKind).
 */
class ShowSupplierHistoryController extends Controller
{
    public function __invoke(Request $request, Supplier $supplier, AuditTrail $auditTrail): Response
    {
        return Inertia::render('srm/suppliers/History', [
            'supplier' => $supplier->only(['id', 'name']),
            'history' => $auditTrail->page(AuditEntry::query()
                ->visibleTo($request->user())
                ->where('audit_entries.supplier_id', $supplier->id), $request),
        ]);
    }
}
