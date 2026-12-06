<?php

namespace Tests\Concerns;

use App\Actions\ApiClients\CreateApiClient;
use App\Companies\CurrentCompany;
use App\Enums\ApiScope;
use App\Enums\Role;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Models\ProjectMember;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\Comment;
use App\Modules\Srm\Models\Contact;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\ContractType;
use App\Modules\Srm\Models\Document;
use App\Modules\Srm\Models\RatingCriterion;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierRating;
use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Storage;

/**
 * Real records for every kind of record the company routes take, so a test can call each route of the
 * app's route list. A new kind of record in a route needs a value here, or the tests that use this fail.
 */
trait FillsRouteRecords
{
    /**
     * One record of the company for every kind of record in a route, each belonging to the same supplier
     * or project where it has one. Keys starting with _ are not route parameters; projectCategory is
     * {category} in the projects' routes (routeRecordKey()). Files go to the local disk, so fake it first.
     *
     * @return array<string, int|string>
     */
    protected function recordsOfEveryKind(Company $company): array
    {
        return app(CurrentCompany::class)->runAs($company, function () use ($company) {
            $supplier = Supplier::factory()->create();
            $contract = Contract::factory()->for($supplier)->create();
            $document = Document::factory()->for($supplier)->create(['file_path' => "companies/{$company->id}/documents/{$supplier->id}/file.pdf"]);
            $certificate = Certificate::factory()->for($supplier)->create([
                'file_path' => "companies/{$company->id}/certificates/{$supplier->id}/file.pdf",
                'file_name' => 'file.pdf',
            ]);
            Storage::disk('local')->put($document->file_path, 'their document');
            Storage::disk('local')->put((string) $certificate->file_path, 'their certificate');
            $project = Project::factory()->withDefaultMilestones()->create();
            $projectCategory = ProjectCategory::factory()->for($project)->create();
            $package = Package::factory()->for($project)->create(['category_id' => $projectCategory->id]);

            return [
                'supplier' => $supplier->id,
                'contact' => Contact::factory()->for($supplier)->create()->id,
                'certificate' => $certificate->id,
                'contract' => $contract->id,
                'document' => $document->id,
                'rating' => SupplierRating::factory()->create(['supplier_id' => $supplier->id])->id,
                'spend' => SupplierSpend::factory()->create(['supplier_id' => $supplier->id])->id,
                'comment' => Comment::factory()->for($supplier)->create()->id,
                'category' => Category::factory()->create()->id,
                'certificateType' => CertificateType::factory()->create()->id,
                'contractType' => ContractType::factory()->create()->id,
                'ratingCriterion' => RatingCriterion::factory()->create()->id,
                'apiClient' => app(CreateApiClient::class)->handle($company, 'Their integration', [ApiScope::SuppliersRead->value], User::factory()->admin()->create()->id)->id,
                'membership' => Membership::factory()->invited()->create(['company_id' => $company->id, 'role' => Role::Buyer])->id,
                'project' => $project->id,
                'projectCategory' => $projectCategory->id,
                'member' => ProjectMember::factory()->for($project)->create()->id,
                'milestone' => $project->milestones()->firstOrFail()->id,
                'package' => $package->id,
                'packageSupplier' => PackageSupplier::factory()->for($package)->for($supplier)->create()->id,
                '_documentFile' => $document->file_path,
                '_certificateFile' => (string) $certificate->file_path,
            ];
        });
    }

    /**
     * The route's address inside the company, with each record parameter taken from $records.
     *
     * @param  array<string, int|string>  $records
     */
    protected function companyRouteUrl(Route $route, Company $company, array $records): string
    {
        $parameters = ['company' => $company->slug];

        foreach (array_diff($route->parameterNames(), ['company']) as $name) {
            $key = $this->routeRecordKey($route, $name);
            $this->assertArrayHasKey($key, $records, "Add a record for {{$name}} to recordsOfEveryKind().");
            $parameters[$name] = $records[$key];
        }

        return route((string) $route->getName(), $parameters);
    }

    /**
     * The modules both call some records {category}: the supplier module's are company-wide, the projects' belong to a project.
     */
    protected function routeRecordKey(Route $route, string $parameter): string
    {
        return $parameter === 'category' && str_starts_with((string) $route->getName(), 'projects.') ? 'projectCategory' : $parameter;
    }
}
