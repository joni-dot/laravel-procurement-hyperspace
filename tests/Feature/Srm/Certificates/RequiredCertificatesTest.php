<?php

namespace Tests\Feature\Srm\Certificates;

use App\Models\User;
use App\Modules\Srm\Compliance\RequiredCertificates;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\Supplier;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class RequiredCertificatesTest extends TestCase
{
    use RefreshDatabase;

    private CertificateType $codeOfConduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->codeOfConduct = CertificateType::factory()->required()->create(['name' => 'Code of conduct']);
        CertificateType::factory()->create(['name' => 'Optional type']);
    }

    public function test_only_active_suppliers_without_a_valid_required_certificate_are_flagged()
    {
        $compliant = Supplier::factory()->active()->create(['name' => 'Compliant']);
        Certificate::factory()->for($compliant)->for($this->codeOfConduct, 'type')->create();

        $neverExpires = Supplier::factory()->active()->create(['name' => 'Never expires']);
        Certificate::factory()->for($neverExpires)->for($this->codeOfConduct, 'type')->create(['expires_on' => null]);

        $expired = Supplier::factory()->active()->create(['name' => 'Expired']);
        Certificate::factory()->for($expired)->for($this->codeOfConduct, 'type')->expired()->create();

        $missing = Supplier::factory()->active()->create(['name' => 'Missing']);
        $prospect = Supplier::factory()->create(['name' => 'Prospect', 'status' => SupplierStatus::Prospect]);

        $suppliers = Supplier::query()->orderBy('name')->get();
        $flagged = app(RequiredCertificates::class)->missingFor($suppliers);

        $this->assertSame([$expired->id => ['Code of conduct'], $missing->id => ['Code of conduct']], $flagged);
        $this->assertEqualsCanonicalizing(
            [$expired->id, $missing->id],
            Supplier::query()->missingRequiredCertificates()->pluck('id')->all(),
            'The list filter and the warnings must agree.',
        );
    }

    public function test_the_list_filter_for_one_type_agrees_with_the_missing_type_ids()
    {
        $insurance = CertificateType::factory()->required()->create(['name' => 'Insurance']);
        $optional = CertificateType::query()->where('is_required', false)->firstOrFail();
        $missingInsurance = Supplier::factory()->active()->create();
        Certificate::factory()->for($missingInsurance)->for($this->codeOfConduct, 'type')->create();
        $missingBoth = Supplier::factory()->active()->create();
        Certificate::factory()->for($missingBoth)->for($insurance, 'type')->expired()->create();
        $compliant = Supplier::factory()->active()->create();
        Certificate::factory()->for($compliant)->for($this->codeOfConduct, 'type')->create();
        Certificate::factory()->for($compliant)->for($insurance, 'type')->create(['expires_on' => null]);
        Supplier::factory()->create(['status' => SupplierStatus::Inactive]);

        $missingIds = app(RequiredCertificates::class)->missingTypeIdsFor(Supplier::query()->orderBy('id')->get());

        $this->assertSame([
            $missingInsurance->id => [$insurance->id],
            $missingBoth->id => [$this->codeOfConduct->id, $insurance->id],
        ], $missingIds);

        foreach ([$this->codeOfConduct, $insurance, $optional] as $type) {
            $this->assertSame(
                array_keys(array_filter($missingIds, fn (array $typeIds) => in_array($type->id, $typeIds, true))),
                Supplier::query()->missingRequiredCertificates($type->id)->orderBy('id')->pluck('id')->all(),
                "The list filter and the missing types must agree for {$type->name}.",
            );
        }
    }

    public function test_nothing_is_flagged_when_no_type_is_required()
    {
        $this->codeOfConduct->update(['is_required' => false]);
        $supplier = Supplier::factory()->active()->create();

        $this->assertSame([], app(RequiredCertificates::class)->missingFor(collect([$supplier])));
        $this->assertSame(0, Supplier::query()->missingRequiredCertificates()->count());
    }

    public function test_the_supplier_list_can_show_only_suppliers_with_missing_certificates()
    {
        Supplier::factory()->active()->create(['name' => 'Missing']);
        $compliant = Supplier::factory()->active()->create(['name' => 'Compliant']);
        Certificate::factory()->for($compliant)->for($this->codeOfConduct, 'type')->create();

        $this->actingAs(User::factory()->create())
            ->get(route('suppliers.index', ['missing_certificates' => 1]))
            ->assertInertia(fn ($page) => $page
                ->has('suppliers.data', 1)
                ->where('suppliers.data.0.name', 'Missing')
                ->where('suppliers.data.0.missing_certificates', ['Code of conduct'])
            );
    }

    public function test_the_supplier_page_shows_what_is_missing()
    {
        $supplier = Supplier::factory()->active()->create();

        $this->actingAs(User::factory()->create())
            ->get(route('suppliers.show', $supplier))
            ->assertInertia(fn ($page) => $page->where('supplier.missing_certificates', ['Code of conduct']));
    }
}
