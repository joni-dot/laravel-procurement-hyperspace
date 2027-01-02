<?php

namespace App\Modules\Srm\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Srm\Actions\Certificates\AddCertificate;
use App\Modules\Srm\Actions\Certificates\ChangeCertificate;
use App\Modules\Srm\Enums\CertificateStatus;
use App\Modules\Srm\Http\Requests\Api\V1\ListCertificatesRequest;
use App\Modules\Srm\Http\Requests\Api\V1\StoreCertificateRequest;
use App\Modules\Srm\Http\Requests\Api\V1\UpdateCertificateRequest;
use App\Modules\Srm\Http\Resources\Api\V1\CertificateResource;
use App\Modules\Srm\Models\Certificate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class CertificateController extends Controller
{
    /**
     * Ordered by id with a cursor, so a system reading page after page never skips or repeats a certificate.
     */
    public function index(ListCertificatesRequest $request): JsonResponse
    {
        $certificates = CertificateResource::selectWhatItShows(Certificate::query())
            ->unless($request->boolean('include_archived'), fn ($query) => $query->whereHas('supplier', fn (Builder $supplier) => $supplier->whereNull('archived_at')))
            ->when($request->validated('supplier_id'), fn ($query, $id) => $query->where('supplier_id', $id))
            ->when($request->validated('certificate_type_id'), fn ($query, $id) => $query->where('certificate_type_id', $id))
            ->when($request->enum('status', CertificateStatus::class), fn ($query, $status) => $query->withStatus($status))
            ->when($request->date('expires_before'), fn ($query, $before) => $query->where('expires_on', '<', $before->toDateString()))
            ->when($request->updatedSince(), fn ($query, $since) => $query->where('updated_at', '>=', $since))
            ->orderBy('id')
            ->cursorPaginate($request->perPage());

        return response()->json([
            'data' => CertificateResource::collection($certificates->getCollection()),
            'next_cursor' => $certificates->nextCursor()?->encode(),
        ]);
    }

    /**
     * Certificates of archived suppliers are found too, as the suppliers themselves are.
     */
    public function show(Certificate $certificate): CertificateResource
    {
        return new CertificateResource($certificate->load(CertificateResource::relations()));
    }

    public function store(StoreCertificateRequest $request, AddCertificate $addCertificate): JsonResponse
    {
        $certificate = $addCertificate->handle($request->supplierId(), $request->certificateAttributes());

        return $this->show($certificate->refresh())
            ->response()
            ->setStatusCode(201)
            ->header('Location', route('api.v1.certificates.show', $certificate));
    }

    public function update(UpdateCertificateRequest $request, Certificate $certificate, ChangeCertificate $changeCertificate): CertificateResource
    {
        return $this->show($changeCertificate->handle($certificate, $request->certificateAttributes()));
    }
}
