<?php

namespace Tests\Feature\Srm\Suppliers;

use App\Models\User;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\Contact;
use App\Modules\Srm\Models\Supplier;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class SupplierAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function existingSupplierRoutes(): array
    {
        return [
            'edit form' => ['get', 'suppliers.edit'],
            'update' => ['put', 'suppliers.update'],
            'archive' => ['post', 'suppliers.archive'],
            'add contact' => ['post', 'suppliers.contacts.store'],
            'update contact' => ['put', 'suppliers.contacts.update'],
            'delete contact' => ['delete', 'suppliers.contacts.destroy'],
            'add certificate' => ['post', 'suppliers.certificates.store'],
            'update certificate' => ['put', 'suppliers.certificates.update'],
            'delete certificate' => ['delete', 'suppliers.certificates.destroy'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function editingRoutes(): array
    {
        return [
            'create form' => ['get', 'suppliers.create'],
            'store' => ['post', 'suppliers.store'],
            ...self::existingSupplierRoutes(),
        ];
    }

    public function test_guests_are_sent_to_login()
    {
        $this->get(route('suppliers.index'))->assertRedirect(route('login'));
        $this->get(route('suppliers.show', Supplier::factory()->create()))->assertRedirect(route('login'));
    }

    public function test_viewers_can_look_at_suppliers()
    {
        $supplier = Supplier::factory()->create();
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->get(route('suppliers.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('can.create', false));

        $this->actingAs($viewer)->get(route('suppliers.show', $supplier))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('can.update', false)
                ->where('can.archive', false)
            );
    }

    public function test_a_json_request_for_a_missing_supplier_does_not_name_the_app_code()
    {
        $this->actingAs(User::factory()->create())
            ->getJson(route('suppliers.show', 999999))
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);
    }

    #[DataProvider('editingRoutes')]
    public function test_viewers_cannot_change_anything(string $method, string $route)
    {
        $contact = Contact::factory()->create();
        $certificate = Certificate::factory()->create(['supplier_id' => $contact->supplier_id]);

        $this->actingAs(User::factory()->create())
            ->call($method, route($route, ['supplier' => $contact->supplier_id, 'contact' => $contact->id, 'certificate' => $certificate->id]), ['name' => 'X'])
            ->assertForbidden();
    }

    #[DataProvider('existingSupplierRoutes')]
    public function test_nobody_can_change_an_archived_supplier(string $method, string $route)
    {
        $supplier = Supplier::factory()->archived()->create();
        $contact = Contact::factory()->for($supplier)->create();
        $certificate = Certificate::factory()->for($supplier)->create();

        $response = $this->actingAs(User::factory()->admin()->create())
            ->call($method, route($route, ['supplier' => $supplier, 'contact' => $contact, 'certificate' => $certificate]), ['name' => 'X']);

        // The edit form, opened before the supplier was archived, says so instead (OutdatedSupplierFormTest).
        match ($route) {
            'suppliers.edit' => $response->assertRedirect(route('suppliers.show', $supplier)),
            'suppliers.update' => $response->assertSessionHasErrors('form_version'),
            default => $response->assertForbidden(),
        };
        $this->assertNotSame('X', $supplier->fresh()?->name);
    }

    public function test_buyers_and_admins_can_open_the_edit_forms()
    {
        $supplier = Supplier::factory()->create();

        foreach ([User::factory()->buyer()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user)->get(route('suppliers.create'))->assertOk();
            $this->actingAs($user)->get(route('suppliers.edit', $supplier))->assertOk();
        }
    }
}
