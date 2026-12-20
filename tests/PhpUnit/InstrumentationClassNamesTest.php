<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Helpers\InstrumentationUtils;
use Antevemus\ASpecification\Repositories\InMemoryRepository;
use Antevemus\ASpecification\Repositories\PartitionRepository;
use Antevemus\ASpecification\Spec;
use Antevemus\ASpecification\Tests\Support\TaggedProbeEntity;
use PHPUnit\Framework\TestCase;

/**
 * InstrumentationClassNamesTest - the class names InstrumentationUtils writes, anonymous classes included.
 *
 * BUG-20261219-HUVE (#83): PHP names an anonymous class with its base, "@anonymous", a NUL byte, the
 * absolute path of the file, the line and a counter. InstrumentationUtils wrote class names with
 * ReflectionClass::getShortName(), which keeps all of that on Linux and, on Windows, cuts at a backslash
 * of the path and loses the base. The root of Spec::specify() is anonymous, so every tree of the fluent
 * DSL carried it. An anonymous class is now written as the short name of its base followed by
 * "@anonymous".
 *
 * - testAnonymousClassesAreNamedByTheirBase, testABackslashInTheFilePathKeepsTheBase: reproduction, red
 *   before the fix.
 * - testNamedClassesKeepTheirShortName: regression, green before and after.
 * - testOnlyTheHelperCallsGetShortName: regression guard over the source of InstrumentationUtils.
 */
final class InstrumentationClassNamesTest extends TestCase
{
    public function testAnonymousClassesAreNamedByTheirBase(): void
    {
        $repository = new class extends InMemoryRepository {
        };
        $specification = Spec::specify(TaggedProbeEntity::class);
        $partition = new PartitionRepository($repository, $specification);

        $this->assertSame(
            "- AbstractCompositeSpecification@anonymous\n",
            InstrumentationUtils::dumpSpecificationTree($specification)
        );
        $this->assertSame(
            "- [Repository] InMemoryRepository@anonymous\n",
            InstrumentationUtils::inspectRepositoryHierarchy($repository)
        );
        $this->assertSame(
            "* [Partition] PartitionRepository (spec: AbstractCompositeSpecification@anonymous)\n",
            InstrumentationUtils::inspectRepositoryHierarchy($partition)
        );
        $this->assertSame('class@anonymous.run()', InstrumentationUtils::buildSimpleClassMethodString(new class {
        }, 'run'));
        $this->assertSame('Countable@anonymous.run()', InstrumentationUtils::buildSimpleClassMethodString(new class implements \Countable {
            public function count(): int
            {
                return 0;
            }
        }, 'run'));

        $listing = InstrumentationUtils::printPartitionRepository($partition);
        $this->assertStringContainsString('[InMemoryRepository@anonymous]', $listing);
        $this->assertStringNotContainsString("\0", $listing);
        $this->assertDoesNotMatchRegularExpression('/\.php:\d+/', $listing, 'no file path in the listing');
    }

    public function testABackslashInTheFilePathKeepsTheBase(): void
    {
        // The Windows directory separator inside the name PHP gives the class: on Linux a directory may
        // have a backslash in its name, on Windows the same path is three nested directories.
        $base = sys_get_temp_dir() . '/aspec-anonymous-name-' . bin2hex(random_bytes(4));
        $directory = $base . '/dir\\with\\backslash';
        $this->assertTrue(mkdir($directory, 0777, true));
        try {
            file_put_contents(
                $directory . '/anonymous.php',
                '<?php return new class extends \\' . InMemoryRepository::class . ' {};'
            );
            $repository = require $directory . '/anonymous.php';

            $this->assertSame(
                "- [Repository] InMemoryRepository@anonymous\n",
                InstrumentationUtils::inspectRepositoryHierarchy($repository)
            );
        } finally {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($base);
        }
    }

    public function testNamedClassesKeepTheirShortName(): void
    {
        $repository = new InMemoryRepository();
        $partition = new PartitionRepository($repository, Spec::equalTo(1));

        $this->assertSame(
            "- AndSpecification\n  - GreaterThanSpecification\n  - EqualSpecification\n",
            InstrumentationUtils::dumpSpecificationTree(Spec::allOf(Spec::greaterThan(18), Spec::equalTo('ADMIN')))
        );
        $this->assertSame("- [Repository] InMemoryRepository\n", InstrumentationUtils::inspectRepositoryHierarchy($repository));
        $this->assertSame(
            "* [Partition] PartitionRepository (spec: EqualSpecification)\n",
            InstrumentationUtils::inspectRepositoryHierarchy($partition)
        );
        $this->assertSame('InstrumentationClassNamesTest.run()', InstrumentationUtils::buildSimpleClassMethodString($this, 'run'));
        $this->assertStringContainsString('[InMemoryRepository]', InstrumentationUtils::printPartitionRepository($partition));
    }

    public function testOnlyTheHelperCallsGetShortName(): void
    {
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents(dirname(__DIR__, 2) . '/src/Helpers/InstrumentationUtils.php')),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        // Every getShortName outside the method shortClassName(), by method and line.
        $found = [];
        $method = null;
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if ($token[0] === T_FUNCTION && is_array($next) && $next[0] === T_STRING) {
                $method = $next[1];
            }
            if ($token[0] === T_STRING && strtolower($token[1]) === 'getshortname' && $method !== 'shortClassName') {
                $found[] = $method . '():' . $token[2];
            }
        }

        $this->assertSame(
            [],
            $found,
            'class names go through InstrumentationUtils::shortClassName(), which handles anonymous classes'
        );
    }
}
