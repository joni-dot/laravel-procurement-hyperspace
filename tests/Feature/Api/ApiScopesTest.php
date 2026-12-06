<?php

namespace Tests\Feature\Api;

use App\Api\ApiScope;
use App\Api\ApiScopes;
use App\Models\ApiClient;
use InvalidArgumentException;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ApiScopesTest extends TestCase
{
    public function test_each_module_registers_its_own_scopes_in_the_order_the_modules_load()
    {
        $this->assertSame(['suppliers:read', 'projects:read'], app(ApiScopes::class)->values());
    }

    public function test_tokens_can_be_issued_for_exactly_the_registered_scopes()
    {
        $this->assertSame(app(ApiScopes::class)->values(), Passport::scopeIds());
        $this->assertSame(app(ApiScopes::class)->values(), Passport::defaultScopes());
    }

    public function test_only_the_projects_scope_is_limited_to_records_an_admin_picks()
    {
        $scopes = app(ApiScopes::class);

        $this->assertNull($scopes->find('suppliers:read')?->records);
        $this->assertSame('projects', $scopes->find('projects:read')?->records?->key());
        $this->assertSame(['projects:read'], array_keys($scopes->records()));
    }

    public function test_an_unknown_scope_is_not_found()
    {
        $this->assertNull(app(ApiScopes::class)->find('contracts:read'));
    }

    public function test_a_scope_cannot_be_registered_twice()
    {
        $this->expectException(InvalidArgumentException::class);

        app(ApiScopes::class)->register(new ApiScope('suppliers:read', fn () => 'Again', fn () => 'Again'));
    }

    public function test_the_audit_log_names_scopes_by_their_labels_and_keeps_an_unknown_one_as_it_is()
    {
        $this->assertSame(['Read suppliers', 'Read projects', 'gone:read'], ApiClient::scopeNames(['suppliers:read', 'projects:read', 'gone:read']));
    }

    public function test_the_api_client_audit_entry_has_a_list_for_each_scope_with_records()
    {
        $field = ApiClient::auditDefinition()->field('projects');

        $this->assertNotNull($field);
        $this->assertSame('list', $field->type->value);
    }
}
