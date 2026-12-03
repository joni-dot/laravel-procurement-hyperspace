<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A pull request that .github/docs-only.sh calls documentation skips every test job but a Markdown
 * format check, so calling a code change documentation would let it merge untested.
 */
class DocsOnlyChangeTest extends TestCase
{
    private string $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = sys_get_temp_dir().'/docs-only-change-test-'.getmypid();
        mkdir($this->repository);
        $this->git('init', '--quiet');
        $this->write(['README.md' => "# Read me\n", 'docs/hosting.md' => "# Hosting\n", 'LICENSE' => "Licence\n", 'app/Thing.php' => "<?php\n"]);
        $this->commit();
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->repository));

        parent::tearDown();
    }

    public function test_top_level_markdown_the_docs_folder_and_tool_notes_are_documentation()
    {
        $this->write([
            'README.md' => "# Read me again\n",
            'docs/hosting.md' => "# Hosted\n",
            'docs/diagram.png' => 'png',
            'docs/käyttöönotto.md' => "# Käyttöönotto\n",
            '.github/PULL_REQUEST_TEMPLATE.md' => "# Template\n",
            '.claude/skills/x/SKILL.md' => "# Skill\n",
        ]);

        $this->assertSame('true', $this->docsOnly());
    }

    /**
     * @param  array<string, string>  $files
     */
    #[DataProvider('codeChanges')]
    public function test_anything_else_runs_every_test(array $files)
    {
        $this->write($files);

        $this->assertSame('false', $this->docsOnly());
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function codeChanges(): array
    {
        return [
            'code' => [['app/Thing.php' => "<?php // changed\n"]],
            'docs and code' => [['README.md' => "# Changed\n", 'composer.json' => '{}']],
            'workflow' => [['.github/workflows/tests.yml' => "name: tests\n"]],
            'not quite markdown' => [['README.md.php' => "<?php\n"]],
            'a folder named like markdown' => [['docs.md/notes.txt' => 'not markdown']],
            'the licence, which the image copies' => [['LICENSE' => "Licence 2\n"]],
            'the notices, which the image copies' => [['THIRD-PARTY-NOTICES.md' => "# Notices\n"]],
            'markdown in a folder the image is built from' => [['resources/js/notes.md' => "# Notes\n"]],
            'markdown in a module' => [['app/Modules/Srm/README.md' => "# Module\n"]],
        ];
    }

    public function test_code_moved_into_the_docs_folder_runs_every_test()
    {
        $this->git('mv', 'app/Thing.php', 'docs/Thing.md');

        $this->assertSame('false', $this->docsOnly());
    }

    public function test_an_empty_change_runs_every_test()
    {
        $this->assertSame('false', trim($this->script('HEAD HEAD')));
    }

    public function test_the_format_check_gets_the_changed_markdown_that_still_exists()
    {
        $this->write(['docs/new.md' => "# New\n", 'README.md' => "# Changed\n"]);
        unlink("{$this->repository}/docs/hosting.md");
        $this->commit();

        $this->assertSame(['README.md', 'docs/new.md'], array_values(array_filter(explode("\n", $this->script('--markdown HEAD^1 HEAD')))));
    }

    private function docsOnly(): string
    {
        $this->commit();

        return trim($this->script('HEAD^1 HEAD'));
    }

    private function script(string $arguments): string
    {
        return (string) shell_exec('cd '.escapeshellarg($this->repository).' && bash '.escapeshellarg(dirname(__DIR__, 2).'/.github/docs-only.sh').' '.$arguments.' 2>&1');
    }

    /**
     * @param  array<string, string>  $files
     */
    private function write(array $files): void
    {
        foreach ($files as $path => $content) {
            $full = "{$this->repository}/{$path}";

            if (! is_dir(dirname($full))) {
                mkdir(dirname($full), recursive: true);
            }

            file_put_contents($full, $content);
        }
    }

    private function commit(): void
    {
        $this->git('add', '--all');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--quiet', '--allow-empty', '-m', 'change');
    }

    private function git(string ...$arguments): void
    {
        exec('git -C '.escapeshellarg($this->repository).' '.implode(' ', array_map(escapeshellarg(...), $arguments)).' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
    }
}
