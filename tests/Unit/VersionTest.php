<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Application;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\ApiDescription;
use Tests\TestCase;

/**
 * The code's version said the same where others read it: the API description (resources/api/openapi.yaml) a website's
 * own tools are written from is of the version the code is, the release — the last jobs of the CI workflow, for a push
 * to main alone — reads it from the code as it stands there, and the release notes have a version's section in every
 * language at once.
 */
final class VersionTest extends TestCase
{
    /** The one workflow that checks and, on main, releases. */
    private const WORKFLOW = '.github/workflows/ci.yml';

    /** What both release jobs ask before anything else: a push, to main, in the project's own repository. */
    private const MAIN_ALONE = "github.event_name == 'push' && github.ref == 'refs/heads/main' && !github.event.repository.fork";

    public function testTheApiDescriptionIsOfTheCodesVersion(): void
    {
        $info = ApiDescription::read()['info'] ?? null;

        self::assertIsArray($info);
        self::assertSame(Application::VERSION, $info['version'] ?? null, 'info.version of resources/api/openapi.yaml');
    }

    /**
     * The release reads the version with sed, from the first line of Application.php that declares the constant: that
     * line is the declaration. A line above it that only looks like one, and no release would start.
     */
    public function testTheReleaseReadsTheCodesVersion(): void
    {
        $workflow = (string) file_get_contents($this->app()->basePath(self::WORKFLOW));
        self::assertStringContainsString(
            'sed -n "/^ *public const VERSION = \'/{s/[^\']*\'\([^\']*\)\'.*/\1/p;q}" app/Core/Application.php',
            $workflow,
            'the workflow reads the version the way this test does: change the two together',
        );

        $source = (string) file_get_contents($this->app()->basePath('app/Core/Application.php'));
        self::assertSame(1, preg_match("/^ *public const VERSION = '([^']*)'/m", $source, $read), 'Application.php declares the version on a line of its own');
        self::assertSame(Application::VERSION, $read[1], 'the first line that reads as the declaration is the declaration');
    }

    /**
     * A release is of a push to main and of nothing else: the two jobs that make it ask so themselves, whatever the
     * workflow is one day started by, begin only once every check has passed, and no other job, and no other workflow,
     * may publish one.
     */
    public function testOnlyAPushToMainReleasesOnceEveryCheckPassed(): void
    {
        $workflows = [];
        foreach (glob($this->app()->basePath('.github/workflows/*.yml')) ?: [] as $file) {
            $workflows[basename($file)] = (string) file_get_contents($file);
        }
        $releasing = array_keys(array_filter($workflows, static fn(string $text): bool => str_contains($text, 'action-gh-release') || str_contains($text, 'scripts/release.php')));
        self::assertSame([basename(self::WORKFLOW)], $releasing, 'one workflow releases');

        $workflow = Yaml::parse($workflows[basename(self::WORKFLOW)]);
        self::assertSame(['main'], $workflow['on']['push']['branches'] ?? null, 'a push starts it on main alone');
        self::assertSame(['contents' => 'read'], $workflow['permissions'] ?? null, 'no job writes the repository unless it says so');

        $jobs = $workflow['jobs'];
        $checks = array_values(array_diff(array_keys($jobs), ['plan', 'release']));
        self::assertSame(['php', 'panels'], $checks);
        self::assertSame($checks, $jobs['plan']['needs'], 'asked only after every check');
        self::assertSame('plan', $jobs['release']['needs']);
        self::assertSame(self::MAIN_ALONE, $jobs['plan']['if']);
        self::assertSame(self::MAIN_ALONE . " && needs.plan.outputs.version != ''", $jobs['release']['if']);

        $writers = array_keys(array_filter($jobs, static fn(array $job): bool => ($job['permissions'] ?? []) !== []));
        self::assertSame(['release'], $writers, 'the job that publishes is the only one given more than a read');
        self::assertSame(['contents' => 'write'], $jobs['release']['permissions']);
        foreach ([...$checks, 'plan'] as $id) {
            self::assertStringNotContainsString('secrets.', (string) json_encode($jobs[$id]), "{$id} is given no secret");
        }
    }

    /**
     * Naming a version's section in docs/Releases.md is what releases it (docs/Releasing.md): every translation of the
     * page names it in that same commit, so each has the English page's sections, one for one.
     */
    public function testEveryTranslationOfTheReleaseNotesHasTheSameSections(): void
    {
        $sections = static fn(string $file): int => substr_count("\n" . file_get_contents($file), "\n## ");
        $docs = $this->app()->basePath('docs');
        $translations = glob("{$docs}/*/Releases.md") ?: [];

        self::assertNotSame([], $translations, 'docs/ has the release notes in another language');
        foreach ($translations as $translation) {
            self::assertSame($sections("{$docs}/Releases.md"), $sections($translation), basename(dirname($translation)) . '/Releases.md has a section for each of the English page\'s');
        }
    }
}
