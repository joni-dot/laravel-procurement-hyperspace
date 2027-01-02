<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Impact\Selection;
use Tests\Impact\TestSelection;

/**
 * bin/test-changed runs only the tests this selection picks, so a rule that picks too few hides a broken
 * test until the full suite runs. When unsure, the rules pick more.
 */
class TestSelectionTest extends TestCase
{
    private const array MAP = [
        'app/Models/Supplier.php' => ['tests/Feature/SupplierTest.php', 'tests/Feature/HomeTest.php'],
        'app/Mail/ContractReminder.php' => ['tests/Feature/ReminderTest.php'],
        'app/Models/Contract.php' => ['tests/Feature/ContractTest.php', 'tests/Feature/DeletedTest.php'],
        // The test that happened to run first, when the migrations ran.
        'app/Companies/CompanyIsolation.php' => ['tests/Unit/ExampleTest.php'],
        'app/Companies/Policies.php' => ['tests/Unit/ExampleTest.php'],
    ];

    private const array TESTS = [
        'tests/Unit/CoverageMapTest.php' => '<?php',
        'tests/Unit/DocsOnlyChangeTest.php' => '<?php',
        'tests/Feature/Api/ApiDescriptionTest.php' => '<?php',
        'tests/Feature/SupplierTest.php' => '<?php use App\Models\Supplier;',
        'tests/Feature/HomeTest.php' => '<?php $this->get("/");',
        'tests/Feature/ReminderTest.php' => '<?php',
        'tests/Feature/ContractTest.php' => '<?php',
        'tests/Feature/PagesTest.php' => "<?php \$page->component('srm/suppliers/Index');",
        'tests/Feature/NewThingTest.php' => '<?php $class = "App\\\\Models\\\\NewThing";',
        'tests/Feature/Srm/RiskTest.php' => '<?php',
        'tests/Feature/TranslationsTest.php' => '<?php',
        'tests/Feature/Platform/CompanySlugTest.php' => '<?php',
        'tests/Unit/ExampleTest.php' => '<?php',
        'tests/Unit/DemoDataSourceTest.php' => '<?php',
        'tests/Unit/ModuleBoundariesTest.php' => '<?php',
        'tests/Unit/NumberInputsTest.php' => '<?php',
        'tests/Unit/Srm/CertificateReminderDefaultsTest.php' => '<?php',
        'tests/Unit/UiComponentImportsTest.php' => '<?php',
        'tests/Unit/TestSelectionTest.php' => '<?php',
    ];

    private const array CODE = [
        'app/Models/Supplier.php' => "<?php namespace App\\Models;\nuse App\\Enums\\Status;\nclass Supplier {}",
        'app/Enums/Status.php' => '<?php namespace App\Enums; enum Status: string { case Active = \'active\'; }',
        'app/Enums/Unused.php' => '<?php namespace App\Enums; enum Unused {}',
        'app/Companies/CompanyIsolation.php' => '<?php namespace App\Companies; class CompanyIsolation { function enable() { Policies::add(); } }',
        'app/Companies/Policies.php' => '<?php namespace App\Companies; class Policies {}',
        'database/migrations/2026_01_01_000000_create_suppliers.php' => "<?php\nuse App\\Companies\\CompanyIsolation;\nreturn new class {};",
        'app/Models/Contract.php' => '<?php namespace App\Models; class Contract {}',
        'app/Models/NewThing.php' => '<?php namespace App\Models; class NewThing { public Supplier $supplier; }',
        'app/Listeners/NewListener.php' => "<?php namespace App\\Listeners;\nuse App\\Models\\Contract;\nclass NewListener {}",
        'app/Mail/ContractReminder.php' => "<?php return view('mail.contract-reminder');",
        'app/Modules/Srm/Risk/NewRule.php' => '<?php namespace App\Modules\Srm\Risk; class NewRule {}',
    ];

    public function test_a_changed_code_file_picks_the_tests_that_ran_it(): void
    {
        $selection = $this->select(['app/Models/Supplier.php']);

        $this->assertFalse($selection->everything);
        $this->assertSame(
            $this->sorted(['tests/Feature/HomeTest.php', 'tests/Feature/SupplierTest.php', ...TestSelection::SOURCE_READERS]),
            $this->sorted($selection->tests()),
        );
    }

    public function test_tests_deleted_since_the_map_was_built_are_left_out(): void
    {
        $this->assertNotContains('tests/Feature/DeletedTest.php', $this->select(['app/Models/Contract.php'])->tests());
    }

    public function test_a_changed_test_picks_itself_and_a_removed_test_picks_nothing(): void
    {
        $this->assertSame(
            ['tests/Feature/HomeTest.php'],
            $this->withoutSourceReaders($this->select(['tests/Feature/HomeTest.php', 'tests/Feature/GoneTest.php'])->tests()),
        );
    }

    public function test_a_file_missing_from_the_map_picks_the_tests_naming_it_and_the_tests_of_the_code_it_uses(): void
    {
        // NewThing names Supplier without an import, because both are in the same namespace.
        $this->assertSame(
            ['tests/Feature/HomeTest.php', 'tests/Feature/NewThingTest.php', 'tests/Feature/SupplierTest.php'],
            $this->withoutSourceReaders($this->select(['app/Models/NewThing.php'])->tests()),
        );

        $this->assertSame(
            ['tests/Feature/ContractTest.php'],
            $this->withoutSourceReaders($this->select(['app/Listeners/NewListener.php'])->tests()),
        );
    }

    public function test_a_file_without_runnable_lines_picks_the_tests_of_the_code_that_uses_it(): void
    {
        // An enum that only lists cases is never "run", so it is missing from the map.
        $this->assertSame(
            ['tests/Feature/HomeTest.php', 'tests/Feature/SupplierTest.php'],
            $this->withoutSourceReaders($this->select(['app/Enums/Status.php'])->tests()),
        );
    }

    public function test_a_file_nothing_is_linked_to_picks_every_test(): void
    {
        $this->assertTrue($this->select(['app/Enums/Unused.php'])->everything);
    }

    public function test_code_the_migrations_use_picks_every_test(): void
    {
        // The map links it only to the first test, which ran the migrations.
        $this->assertTrue($this->select(['app/Companies/CompanyIsolation.php'])->everything);
        $this->assertTrue($this->select(['app/Companies/Policies.php'])->everything, 'used through other code');
    }

    public function test_a_module_file_missing_from_the_map_picks_its_modules_tests(): void
    {
        $this->assertContains('tests/Feature/Srm/RiskTest.php', $this->select(['app/Modules/Srm/Risk/NewRule.php'])->tests());
    }

    public function test_paths_without_narrower_rules_pick_every_test(): void
    {
        foreach ([
            'database/migrations/2026_01_01_000000_create_things.php',
            'app/Modules/Srm/Database/Migrations/2026_01_01_000000_create_things.php',
            'config/app.php',
            'routes/web.php',
            'bootstrap/app.php',
            'composer.lock',
            'phpunit.xml',
            'tests/Concerns/RefreshDatabase.php',
            'lang/en/validation.php',
            'resources/views/app.blade.php',
            'docker/app/php.ini',
        ] as $path) {
            $this->assertTrue($this->select([$path])->everything, $path);
        }
    }

    public function test_docs_and_browser_tests_pick_nothing(): void
    {
        $selection = $this->select(['README.md', 'docs/hosting.md', '.github/workflows/tests.yml', 'tests/Browser/viewer/home.spec.ts', 'bin/agents/agent-test']);

        $this->assertTrue($selection->isEmpty());
    }

    public function test_frontend_files_pick_the_source_readers_and_a_page_the_tests_naming_it(): void
    {
        $this->assertSame(
            $this->sorted(TestSelection::SOURCE_READERS),
            $this->sorted($this->select(['resources/js/components/AppSidebar.vue', 'lang/en.json', 'package.json', 'public/robots.txt'])->tests()),
        );

        $this->assertSame(
            ['tests/Feature/PagesTest.php'],
            $this->withoutSourceReaders($this->select(['resources/js/pages/srm/suppliers/Index.vue'])->tests()),
        );
    }

    public function test_a_script_a_test_runs_picks_that_test(): void
    {
        $this->assertSame(['tests/Unit/DocsOnlyChangeTest.php'], $this->select(['.github/docs-only.sh'])->tests());
    }

    public function test_the_api_description_picks_the_test_that_checks_it(): void
    {
        $this->assertSame(['tests/Feature/Api/ApiDescriptionTest.php'], $this->select(['resources/api/openapi.yaml'])->tests());
    }

    public function test_a_public_file_picks_the_test_that_reserves_public_names(): void
    {
        $this->assertContains('tests/Feature/Platform/CompanySlugTest.php', $this->select(['public/pricing.html'])->tests());
    }

    public function test_a_mail_view_picks_the_tests_of_the_code_that_shows_it(): void
    {
        $this->assertSame(
            ['tests/Feature/ReminderTest.php'],
            $this->withoutSourceReaders($this->select(['resources/views/mail/contract-reminder.blade.php'])->tests()),
        );
    }

    public function test_the_selection_tooling_picks_its_own_test(): void
    {
        $this->assertSame(
            TestSelection::OWN_TESTS,
            $this->withoutSourceReaders($this->select(['tests/Impact/TestSelection.php'])->tests()),
        );
    }

    public function test_the_named_tests_exist(): void
    {
        foreach ([...TestSelection::SOURCE_READERS, ...TestSelection::OWN_TESTS, ...array_values(TestSelection::FILE_TESTS)] as $test) {
            $this->assertFileExists(dirname(__DIR__, 2).'/'.$test);
        }
    }

    /**
     * @param  list<string>  $changed
     */
    private function select(array $changed): Selection
    {
        return new TestSelection(self::MAP, self::TESTS, self::CODE)->select($changed);
    }

    /**
     * @param  list<string>  $tests
     * @return list<string>
     */
    private function withoutSourceReaders(array $tests): array
    {
        return array_values(array_diff($tests, TestSelection::SOURCE_READERS));
    }

    /**
     * @param  list<string>  $tests
     * @return list<string>
     */
    private function sorted(array $tests): array
    {
        sort($tests);

        return $tests;
    }
}
