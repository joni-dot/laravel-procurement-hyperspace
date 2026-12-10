<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Impact\BrowserTestSelection;
use Tests\Impact\FrontendImports;
use Tests\Impact\PageMap;
use Tests\Impact\Selection;

/**
 * bin/browser-test --changed runs only the specs this selection picks, so a rule that picks too few hides a
 * broken page until GitHub runs every browser test. When unsure, the rules pick more.
 */
class BrowserTestSelectionTest extends TestCase
{
    private const array FRONTEND = [
        'resources/js/app.ts' => "import AppLayout from '@/layouts/AppLayout.vue';\nimport { trans } from './lib/i18n';",
        'resources/js/layouts/AppLayout.vue' => "<script setup lang=\"ts\">\nimport AppSidebar from '@/components/AppSidebar.vue';\n</script>",
        'resources/js/components/AppSidebar.vue' => '<template><nav /></template>',
        'resources/js/lib/i18n.ts' => "const files = import.meta.glob<Messages>('../../../lang/*.json');",
        'resources/js/pages/srm/suppliers/Show.vue' => "<script setup lang=\"ts\">\nimport RatingList from '@/components/srm/ratings/RatingList.vue';\nimport PageSections from '../../../components/PageSections.vue';\n</script>",
        'resources/js/pages/srm/suppliers/Index.vue' => "<script setup lang=\"ts\">\nimport DataTable from '@/components/data-table';\nimport type { Supplier } from '@/types/srm';\n</script>",
        'resources/js/pages/ppr/projects/Show.vue' => "<script setup lang=\"ts\">\nimport { packageRisk } from '@/lib/ppr/packageRisk';\n</script>",
        'resources/js/pages/Home.vue' => "<script setup lang=\"ts\">\nimport PageSections from '@/components/PageSections.vue';\n</script><template>{{ \$t('Welcome back') }}</template>",
        'resources/js/components/srm/ratings/RatingList.vue' => "<template>{{ \$t('No ratings yet.') }}</template>",
        'resources/js/components/data-table/index.ts' => "export { default as DataTable } from './DataTable.vue';",
        'resources/js/components/data-table/DataTable.vue' => '<template><table /></template>',
        'resources/js/components/PageSections.vue' => "const components = import.meta.glob<Component>('../sections/**/*.vue', { eager: true });",
        'resources/js/sections/srm/SupplierAttention.vue' => '<template><section /></template>',
        'resources/js/lib/ppr/packageRisk.ts' => 'export function packageRisk() {}',
        'resources/js/lib/unused.ts' => 'export const unused = 1;',
        'resources/js/types/srm.ts' => 'export type Supplier = {};',
        'resources/js/pages/admin/Reports.vue' => '<template><main /></template>',
    ];

    private const array CODE = [
        'app/Modules/Srm/Http/Controllers/SupplierController.php' => "<?php return Inertia::render('srm/suppliers/Show', ['message' => __('Supplier saved.')]);",
        'app/Modules/Srm/Models/Supplier.php' => '<?php class Supplier {}',
        'app/Models/Unseen.php' => '<?php class Unseen {}',
        'app/Modules/Srm/Http/Controllers/CertificateController.php' => '<?php return back()->with(\'status\', __(\'Certificate added.\'));',
        'app/Modules/Sourcing/Http/Controllers/PackageSupplierController.php' => '<?php return back();',
    ];

    private const array PHP_MAP = [
        'app/Modules/Srm/Models/Supplier.php' => ['tests/Feature/Srm/SupplierIndexTest.php'],
    ];

    private const array PHP_TESTS = [
        'tests/Feature/Srm/SupplierIndexTest.php' => "<?php \$page->component('srm/suppliers/Index');",
    ];

    private const array PAGES_BY_SPEC = [
        'tests/Browser/buyer/suppliers.spec.ts' => ['Home', 'srm/suppliers/Index', 'srm/suppliers/Show'],
        'tests/Browser/viewer/home.spec.ts' => ['Home'],
        'tests/Browser/admin/projects.spec.ts' => ['Home', 'ppr/projects/Show'],
        'tests/Browser/viewer/unknown-address.spec.ts' => [],
    ];

    private const array SPECS = [
        'tests/Browser/buyer/suppliers.spec.ts' => "await expect(page.getByText('Supplier saved.')).toBeVisible();",
        'tests/Browser/viewer/home.spec.ts' => '',
        'tests/Browser/admin/projects.spec.ts' => "await expect(page.getByText('Milestone added.')).toBeVisible();",
        'tests/Browser/viewer/unknown-address.spec.ts' => '',
        'tests/Browser/viewer/new.spec.ts' => '',
    ];

    /** Specs the page map knows nothing of: run whenever anything is picked. */
    private const array UNMAPPED = ['tests/Browser/viewer/new.spec.ts', 'tests/Browser/viewer/unknown-address.spec.ts'];

    public function test_a_changed_component_picks_the_specs_that_open_the_pages_showing_it(): void
    {
        $this->assertPicks(['tests/Browser/buyer/suppliers.spec.ts'], ['resources/js/components/srm/ratings/RatingList.vue']);
    }

    public function test_imports_through_an_index_file_and_relative_paths_are_followed(): void
    {
        $this->assertPicks(['tests/Browser/buyer/suppliers.spec.ts'], ['resources/js/components/data-table/DataTable.vue']);
        // Home shows the page sections, and every spec here opens Home.
        $this->assertPicks($this->specsOpening('Home'), ['resources/js/components/PageSections.vue']);
    }

    public function test_a_file_loaded_by_import_meta_glob_picks_the_pages_of_the_file_that_globs_it(): void
    {
        $this->assertPicks($this->specsOpening('Home'), ['resources/js/sections/srm/SupplierAttention.vue']);
    }

    public function test_a_changed_page_picks_the_specs_that_open_it(): void
    {
        $this->assertPicks(['tests/Browser/admin/projects.spec.ts'], ['resources/js/pages/ppr/projects/Show.vue']);
    }

    public function test_a_file_app_ts_shows_on_every_page_runs_every_spec(): void
    {
        $this->assertTrue($this->select(['resources/js/components/AppSidebar.vue'])->everything);
        $this->assertTrue($this->select(['resources/js/app.ts'])->everything);
    }

    public function test_a_file_no_page_uses_picks_nothing(): void
    {
        $this->assertTrue($this->select(['resources/js/lib/unused.ts'])->isEmpty());
    }

    public function test_a_type_file_picks_the_pages_that_import_it(): void
    {
        $this->assertPicks(['tests/Browser/buyer/suppliers.spec.ts'], ['resources/js/types/srm.ts']);
    }

    public function test_a_changed_spec_picks_itself_and_a_removed_spec_picks_nothing(): void
    {
        // A changed spec reaches no page, so the specs the page map doesn't know aren't needed.
        $this->assertSame(['tests/Browser/viewer/home.spec.ts'], $this->select(['tests/Browser/viewer/home.spec.ts', 'tests/Browser/viewer/gone.spec.ts'])->tests());
    }

    public function test_php_code_picks_the_pages_it_names_and_the_pages_of_the_php_tests_that_ran_it(): void
    {
        $this->assertPicks(['tests/Browser/buyer/suppliers.spec.ts'], ['app/Modules/Srm/Http/Controllers/SupplierController.php']);
        $this->assertPicks(['tests/Browser/buyer/suppliers.spec.ts'], ['app/Modules/Srm/Models/Supplier.php']);
    }

    public function test_module_code_that_names_no_page_picks_the_specs_of_its_module_pages(): void
    {
        // A controller that redirects back, and PHP tests that check the redirect: no page name anywhere.
        $this->assertPicks(['tests/Browser/buyer/suppliers.spec.ts'], ['app/Modules/Srm/Http/Controllers/CertificateController.php']);
        $this->assertPicks(
            ['tests/Browser/buyer/suppliers.spec.ts', 'tests/Browser/admin/projects.spec.ts'],
            ['app/Modules/Sourcing/Http/Controllers/PackageSupplierController.php'],
        );
    }

    public function test_core_code_that_names_no_page_runs_every_spec(): void
    {
        $this->assertTrue($this->select(['app/Models/Unseen.php'])->everything);
    }

    public function test_without_a_php_test_map_changed_php_code_runs_every_spec(): void
    {
        $this->assertTrue($this->selection(phpMap: null)->select(['app/Modules/Srm/Models/Supplier.php'])->everything);
    }

    public function test_specs_the_page_map_does_not_know_run_when_only_they_could_open_the_changed_page(): void
    {
        $this->assertSame(self::UNMAPPED, $this->select(['resources/js/pages/admin/Reports.vue'])->tests());
    }

    public function test_a_language_file_that_is_not_a_json_of_texts_runs_every_spec(): void
    {
        $this->assertTrue($this->select(['lang/en/validation.php'])->everything);
    }

    public function test_a_changed_text_picks_the_pages_that_show_it(): void
    {
        $this->assertPicks(['tests/Browser/buyer/suppliers.spec.ts'], ['lang/en.json', 'lang/en.json#No ratings yet.']);
        $this->assertPicks(['tests/Browser/buyer/suppliers.spec.ts'], ['lang/en.json#Supplier saved.']);
        $this->assertTrue($this->select(['lang/en.json', 'lang/en.json#Nobody shows this'])->isEmpty());
    }

    public function test_a_changed_text_picks_the_specs_that_check_it_even_when_no_page_is_known(): void
    {
        // Sent by a controller that redirects back, so no page name links the text to a spec.
        $this->assertSame(['tests/Browser/admin/projects.spec.ts'], $this->select(['lang/en.json#Milestone added.'])->tests());
    }

    public function test_a_text_is_found_as_it_reads_not_as_json_escapes_it(): void
    {
        $selection = $this->selection(frontend: ['resources/js/pages/Home.vue' => "<template>{{ \$t('Say \"hi\"') }}</template>"]);

        $this->assertContains('tests/Browser/viewer/home.spec.ts', $selection->select(['lang/en.json#Say \\"hi\\"'])->tests());
    }

    public function test_shared_setup_and_server_wiring_run_every_spec(): void
    {
        foreach ([
            'tests/Browser/support/test.ts', 'tests/Browser/sign-in.setup.ts', 'playwright.config.ts', 'package.json',
            'resources/css/app.css', 'resources/views/app.blade.php', 'routes/web.php', 'app/Modules/Srm/routes/suppliers.php',
            'app/Http/Middleware/HandleInertiaRequests.php', 'app/Modules/Srm/SrmServiceProvider.php', 'bootstrap/app.php',
            'config/app.php', 'database/seeders/BrowserTestSeeder.php', 'database/factories/UserFactory.php',
            'app/Modules/Ppr/Database/Migrations/2026_01_01_000000_create_packages.php', 'composer.lock', 'something/unknown.txt',
        ] as $path) {
            $this->assertTrue($this->select([$path])->everything, "{$path} should run every spec");
        }
    }

    public function test_documentation_php_tests_and_mail_views_pick_nothing(): void
    {
        $this->assertTrue($this->select([
            'README.md', 'docs/hosting.md', 'bin/test-changed', '.github/workflows/tests.yml', 'tests/Feature/HomeTest.php',
            'tests/Impact/BrowserTestSelection.php', 'resources/views/mail/srm/reminder.blade.php', 'resources/api/openapi.yaml',
        ])->isEmpty());
    }

    public function test_every_choice_says_why(): void
    {
        $reasons = $this->select(['resources/js/components/srm/ratings/RatingList.vue', 'README.md'])->reasons();

        $this->assertContains('resources/js/components/srm/ratings/RatingList.vue: the pages that show it (1 pages)', $reasons);
        $this->assertContains('README.md: no browser test notices it', $reasons);
        $this->assertContains('(page map): specs the page map knows no pages of', $reasons);
    }

    public function test_the_page_map_joins_the_lines_of_every_file_and_skips_broken_ones(): void
    {
        $folder = sys_get_temp_dir().'/page-map-'.getmypid();
        @mkdir($folder);
        file_put_contents("{$folder}/main-1.jsonl", "{\"spec\":\"tests/Browser/a.spec.ts\",\"pages\":[\"Home\"]}\nnot json\n{\"spec\":\"tests/Browser/b.spec.ts\",\"pages\":[]}\n");
        file_put_contents("{$folder}/main-2.jsonl", "{\"spec\":\"tests/Browser/a.spec.ts\",\"pages\":[\"srm/suppliers/Index\",\"Home\"]}\n{\"pages\":[\"Home\"]}\n");

        try {
            $this->assertSame(
                ['tests/Browser/a.spec.ts' => ['Home', 'srm/suppliers/Index'], 'tests/Browser/b.spec.ts' => []],
                PageMap::load(["{$folder}/main-1.jsonl", "{$folder}/main-2.jsonl"]),
            );
        } finally {
            array_map(unlink(...), glob("{$folder}/*") ?: []);
            rmdir($folder);
        }
    }

    /**
     * @param  list<string>  $expected  specs picked through pages, before the unmapped ones are added
     * @param  list<string>  $changed
     */
    private function assertPicks(array $expected, array $changed): void
    {
        $selection = $this->select($changed);

        $this->assertFalse($selection->everything);
        $this->assertSame($this->sorted([...$expected, ...self::UNMAPPED]), $selection->tests());
    }

    /**
     * @return list<string>
     */
    private function specsOpening(string $page): array
    {
        return array_keys(array_filter(self::PAGES_BY_SPEC, fn (array $pages): bool => in_array($page, $pages, true)));
    }

    /**
     * @param  list<string>  $changed
     */
    private function select(array $changed): Selection
    {
        return $this->selection()->select($changed);
    }

    /**
     * @param  array<string, string>  $frontend
     * @param  array<string, list<string>>|null  $phpMap
     */
    private function selection(array $frontend = [], ?array $phpMap = self::PHP_MAP): BrowserTestSelection
    {
        $frontend = [...self::FRONTEND, ...$frontend];

        return new BrowserTestSelection(
            self::PAGES_BY_SPEC,
            self::SPECS,
            new FrontendImports($frontend),
            $frontend,
            self::CODE,
            $phpMap,
            self::PHP_TESTS,
        );
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }
}
