<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Actions\Suppliers\SaveSupplier;
use App\Modules\Srm\Compliance\SupplierRisk;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Http\Requests\Api\V1\ListSuppliersRequest;
use App\Modules\Srm\Http\Requests\Api\V1\WriteSupplierRequest;
use App\Modules\Srm\Http\Resources\Api\V1\SupplierResource;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\SupplierFields;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class SupplierController extends Controller
{
    /**
     * Ordered by id with a cursor, so a system reading page after page never skips or repeats a supplier.
     */
    public function index(ListSuppliersRequest $request, SupplierRisk $supplierRisk): JsonResponse
    {
        $suppliers = Supplier::query()
            ->select(SupplierResource::COLUMNS)
            ->with('categories:id,name')
            ->unless($request->boolean('include_archived'), fn ($query) => $query->whereNull('archived_at'))
            ->when($request->validated('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->updatedSince(), fn ($query, $since) => $query->where('updated_at', '>=', $since))
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

        $risks = $supplierRisk->assess($suppliers->getCollection());

        return response()->json([
            'data' => $suppliers->getCollection()->map(
                fn (Supplier $supplier) => new SupplierResource($supplier, $risks[$supplier->id]['level']),
            ),
            'next_cursor' => $suppliers->nextCursor()?->encode(),
        ]);
    }

    public function show(Supplier $supplier, SupplierRisk $supplierRisk): SupplierResource
    {
        $supplier->load('categories:id,name');

        return new SupplierResource($supplier, $supplierRisk->assess(collect([$supplier]))[$supplier->id]['level']);
    }

    /**
     * A system adds a supplier it already deals with, so it starts active; the app's form lets a person choose.
     * The audit entry names the API client (AuthenticateApiClient).
     */
    public function store(WriteSupplierRequest $request, SaveSupplier $saveSupplier, SupplierRisk $supplierRisk): JsonResponse
    {
        $supplier = new Supplier($request->supplierAttributes());
        $supplier->status = SupplierStatus::Active;
        $this->save($saveSupplier, $supplier, $request);

        return $this->show($supplier->refresh(), $supplierRisk)
            ->response()
            ->setStatusCode(201)
            ->header('Location', route('api.v1.suppliers.show', $supplier));
    }

    public function update(WriteSupplierRequest $request, Supplier $supplier, SaveSupplier $saveSupplier, SupplierRisk $supplierRisk): SupplierResource
    {
        $this->save($saveSupplier, $supplier->fill($request->supplierAttributes()), $request);

        return $this->show($supplier, $supplierRisk);
    }

    /**
     * The numbers are checked before saving, but another request (a system retrying after a timeout) can save the
     * same number in between. The database refuses it; the system gets the same answer as for any taken number.
     */
    private function save(SaveSupplier $saveSupplier, Supplier $supplier, WriteSupplierRequest $request): void
    {
        try {
            $saveSupplier->handle($supplier, $request->categories());
        } catch (UniqueConstraintViolationException $exception) {
            $field = str_contains($exception->getMessage(), 'business_id') ? 'business_id' : 'supplier_number';

            throw ValidationException::withMessages([$field => SupplierFields::messages()["{$field}.unique"]]);
        }
    }
}
