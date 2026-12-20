<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Concurrent\SemaphoreSynchronizer;
use Antevemus\ASpecification\Concurrent\SysVSemaphoreSynchronizer;
use Antevemus\ASpecification\Contracts\Concurrent\ISynchronizer;
use Antevemus\ASpecification\Helpers\InstrumentationUtils;
use Antevemus\ASpecification\Repositories\InMemoryRepository;
use Antevemus\ASpecification\Repositories\PartitionRepository;
use Antevemus\ASpecification\Repositories\PersistentPartitionRepository;
use Antevemus\ASpecification\Repositories\Serialization\JsonEntitySerializer;
use Antevemus\ASpecification\Spec;
use Antevemus\ASpecification\Specifications\Collection\AllEntitiesSpecification;
use Antevemus\ASpecification\Tests\Support\NonPublicStateEntity;
use Antevemus\ASpecification\Tests\Support\ObjectIdEntity;
use Antevemus\ASpecification\Tests\Support\TaggedProbeEntity;
use PHPUnit\Framework\TestCase;

/**
 * PhpRuntimeDeprecationsTest - the library raises no deprecation on the PHP versions it supports.
 *
 * BUG-20261216-NAJ5 (#77): PHP 8.5 deprecated ReflectionProperty::setAccessible(), which has had no
 * effect since PHP 8.1. The serializer and InstrumentationUtils called it once per property, and the
 * notice went to the output of every process (the child writers of Module 5 filled their pipes while
 * holding the file lock and the others timed out).
 *
 * - testSerializerAndTreeDumpRaiseNoDeprecation: reproduction. Red on PHP 8.5 and 8.6 before the fix,
 *   green on 8.2 to 8.4 either way (the method only became deprecated in 8.5).
 * - testRoundTripKeepsNonPublicState: regression. Reflection still reads and writes non-public state.
 * - testSourceTreeNeverCallsSetAccessible: regression guard, red on every version if the call returns.
 *
 * BUG-20261218-CT7I (#80): PHP 8.5 also deprecated SplObjectStorage::attach(), contains() and detach()
 * in favour of offsetSet(), offsetExists() and offsetUnset() (same behaviour since PHP 5.3). The
 * partition graph, the fiber depth of the semaphores and AbstractCompositeSpecification used them.
 *
 * - testPartitionsAndSemaphoresRaiseNoDeprecation: reproduction. Red on PHP 8.5 before the fix.
 * - testPartitionGraphAndFiberDepthKeepTheirBehaviour: regression. Same graph, same reentrancy.
 * - testSourceTreeNeverCallsDeprecatedSplObjectStorageMethods: regression guard, red on every
 *   version if one of the three methods is called again on a SplObjectStorage of src/ (it is the
 *   only proof for the calls no public path reaches).
 *
 * BUG-20261216-EXMF (#78): PHP 8.6 deprecated functions named is(), and the notice comes at compile
 * time, both from the declaration in src/DSL/functions.php (which Composer loads in every process) and
 * from any `use function ...\is` import. From 2.21.0 the DSL declares is() only below PHP 8.6, in
 * src/DSL/is.php, deprecated in favour of equalTo(); it goes away in 3.0.0.
 *
 * - testLoadingTheLibraryRaisesNoDeprecation: reproduction. A child process loads the files Composer
 *   loads for the library and prints nothing but "ok". Red on PHP 8.6 before the fix.
 * - testDslIsIsDeclaredOnlyBelowPhp86AndStaysAnAlias: regression. Below 8.6 is() still answers like
 *   Spec::is() (equalTo() for a value); from 8.6 on it does not exist.
 * - testNoLoadedFileDeclaresOrImportsAFunctionNamedIs: regression guard, red on every version if a file
 *   Composer loads declares is() again or a file of src/ or tests/ imports it.
 *
 * BUG-20261219-F3HC (#82): PHP 8.6 deprecated spl_object_hash(). The library used it to give a text to
 * an object: the key of an entity whose identifier is not scalar (InMemoryRepository, PartitionRepository,
 * InMemoryAndFileRepository), the id of a PersistentPartitionRepository with nothing persistent below it
 * and AbstractEntity::hashCode() of an object identifier. Since PHP 8.1 that text is spl_object_id() in 16
 * hexadecimal digits followed by 16 zeros, which Helpers\ObjectHash now builds without the function.
 *
 * - testObjectKeysRaiseNoDeprecation: reproduction. Red on PHP 8.6 before the fix.
 * - testObjectKeysKeepTheFormatOfSplObjectHash: regression. The same 32 hexadecimal digits as before (equal
 *   to spl_object_hash() below 8.6), and an object never takes the key of a scalar identifier.
 * - testSourceTreeNeverCallsSplObjectHash: regression guard, red on every version if src/ calls it again.
 */
final class PhpRuntimeDeprecationsTest extends TestCase
{
    public function testSerializerAndTreeDumpRaiseNoDeprecation(): void
    {
        $deprecations = $this->collectDeprecations(static function (): void {
            $serializer = new JsonEntitySerializer(NonPublicStateEntity::class);
            $json = $serializer->serialize(new NonPublicStateEntity('k', 7, ['a' => 1]));
            $serializer->deserialize($json, NonPublicStateEntity::class);
            InstrumentationUtils::dumpSpecificationTree(Spec::specify(\stdClass::class));
        });

        $this->assertSame([], $deprecations, 'Deprecations raised on PHP ' . PHP_VERSION);
    }

    public function testRoundTripKeepsNonPublicState(): void
    {
        $serializer = new JsonEntitySerializer(NonPublicStateEntity::class);
        $original = new NonPublicStateEntity('k', 7, ['a' => 1, 'b' => 2]);

        $copy = $serializer->deserialize($serializer->serialize($original), NonPublicStateEntity::class);

        $this->assertInstanceOf(NonPublicStateEntity::class, $copy);
        $this->assertSame($original->getEntityId(), $copy->getEntityId());
        $this->assertSame('k', $copy->getSecret());
        $this->assertSame(7, $copy->getLevel());
        $this->assertSame(['a' => 1, 'b' => 2], $copy->getCounters());

        // The composite built by specify() has no child yet, so dumpSpecificationTree(), which walks
        // ICompositeSpecification::getSpecifications(), prints only its own line.
        $dump = InstrumentationUtils::dumpSpecificationTree(Spec::specify(\stdClass::class));
        $this->assertStringStartsWith('- AbstractCompositeSpecification@anonymous', $dump);
        $this->assertSame(1, substr_count($dump, "\n"), $dump);
    }

    public function testSourceTreeNeverCallsSetAccessible(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $calls = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $tokens = token_get_all((string) file_get_contents($file->getPathname()));
            $previous = null;
            foreach ($tokens as $token) {
                if (!is_array($token)) {
                    $previous = $token;
                    continue;
                }
                if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $isMember = is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true);
                if ($isMember && $token[0] === T_STRING && strcasecmp($token[1], 'setAccessible') === 0) {
                    $calls[] = substr($file->getPathname(), strlen($src) + 1) . ':' . $token[2];
                }
                $previous = $token;
            }
        }
        sort($calls);

        $this->assertSame([], $calls, 'setAccessible() has had no effect since PHP 8.1 and is deprecated since 8.5');
    }

    public function testPartitionsAndSemaphoresRaiseNoDeprecation(): void
    {
        $deprecations = $this->collectDeprecations(function (): void {
            $this->exercisePartitionGraph();
            $this->exerciseFiberDepth(new SemaphoreSynchronizer(3));
            if (SysVSemaphoreSynchronizer::isSupported()) {
                $sync = new SysVSemaphoreSynchronizer('aspec-deprecation-probe-' . getmypid(), 3);
                try {
                    $this->exerciseFiberDepth($sync);
                } finally {
                    $sync->remove();
                }
            }
        });

        $this->assertSame([], $deprecations, 'Deprecations raised on PHP ' . PHP_VERSION);
    }

    public function testPartitionGraphAndFiberDepthKeepTheirBehaviour(): void
    {
        [$partitions, $tags, $recursiveTags] = $this->exercisePartitionGraph();
        $this->assertCount(2, $partitions, 'the equivalent partition replaces the first one, it is not added');
        $this->assertCount(2, array_unique(array_map('spl_object_id', $partitions)));
        $this->assertSame(['a', 'b'], $tags, 'the entities of the replaced partition move to the new one');
        $this->assertSame($tags, $recursiveTags, 'the recursive walk finds the same entities as the indexed one');

        $sync = new SemaphoreSynchronizer(3);
        $this->assertSame(['depth' => true, 'nested' => true], $this->exerciseFiberDepth($sync));
        $this->assertSame(3, $sync->getAvailablePermits(), 'the fiber gave its permit back');
        $this->assertFalse($sync->hasAcquiredPermit());
    }

    public function testSourceTreeNeverCallsDeprecatedSplObjectStorageMethods(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $operators = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
        $calls = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ));

            // Names of the variables and properties of the file that hold a SplObjectStorage: typed
            // (property or parameter) or assigned a new one.
            $storages = [];
            foreach ($tokens as $i => $t) {
                if (!is_array($t) || !in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || ltrim($t[1], '\\') !== 'SplObjectStorage') {
                    continue;
                }
                $next = $tokens[$i + 1] ?? null;
                if (is_array($next) && $next[0] === T_VARIABLE) {
                    $storages[substr($next[1], 1)] = true;
                }
                $new = $tokens[$i - 1] ?? null;
                $target = $tokens[$i - 3] ?? null;
                if (is_array($new) && $new[0] === T_NEW && ($tokens[$i - 2] ?? null) === '=' && is_array($target) && in_array($target[0], [T_VARIABLE, T_STRING], true)) {
                    $storages[ltrim($target[1], '$')] = true;
                }
            }

            foreach ($tokens as $i => $receiver) {
                $arrow = $tokens[$i + 1] ?? null;
                $method = $tokens[$i + 2] ?? null;
                if (!is_array($receiver) || !is_array($arrow) || !is_array($method)
                    || !in_array($arrow[0], $operators, true) || $method[0] !== T_STRING
                    || !in_array(strtolower($method[1]), ['attach', 'contains', 'detach'], true)) {
                    continue;
                }
                $name = null;
                if ($receiver[0] === T_VARIABLE) {
                    $name = substr($receiver[1], 1);
                } elseif ($receiver[0] === T_STRING && is_array($tokens[$i - 1] ?? null) && in_array($tokens[$i - 1][0], $operators, true)) {
                    $name = $receiver[1];
                }
                if ($name !== null && isset($storages[$name])) {
                    $calls[] = substr($file->getPathname(), strlen($src) + 1) . ':' . $method[2] . ' ' . $method[1] . '()';
                }
            }
        }
        sort($calls);

        $this->assertSame([], $calls, 'SplObjectStorage::attach(), contains() and detach() are deprecated since PHP 8.5: use offsetSet(), offsetExists() and offsetUnset()');
    }

    public function testLoadingTheLibraryRaisesNoDeprecation(): void
    {
        $code = '';
        foreach ($this->composerAutoloadFiles() as $path) {
            $code .= 'require ' . var_export($path, true) . ';';
        }
        $code .= 'echo "ok";';

        $process = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stdout', '-d', 'log_errors=0', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);

        $this->assertSame('ok', trim($output), 'Loading the library printed more than "ok" on PHP ' . PHP_VERSION);
        $this->assertSame(0, $exitCode);
    }

    public function testDslIsIsDeclaredOnlyBelowPhp86AndStaysAnAlias(): void
    {
        // Called by name: a direct call or a `use function` import of is() is itself deprecated on PHP 8.6.
        $is = 'Antevemus\\ASpecification\\DSL\\is';
        if (\PHP_VERSION_ID >= 80600) {
            $this->assertFalse(function_exists($is), 'PHP 8.6 deprecated functions named is(): the DSL does not declare it there (use equalTo())');
            return;
        }

        $this->assertTrue(function_exists($is), 'below PHP 8.6 the deprecated DSL is() is still declared');
        $leaf = $is('a');
        $this->assertInstanceOf(get_class(Spec::equalTo('a')), $leaf);
        $this->assertTrue(Spec::property('tag', $leaf)->isSatisfiedBy(new TaggedProbeEntity('a')));
        $this->assertFalse(Spec::property('tag', $leaf)->isSatisfiedBy(new TaggedProbeEntity('b')));
        $inner = Spec::equalTo('a');
        $this->assertSame(get_class(Spec::is($inner)), get_class($is($inner)), 'a specification goes through the same wrapper as Spec::is()');
    }

    public function testNoLoadedFileDeclaresOrImportsAFunctionNamedIs(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach ($this->composerAutoloadFiles() as $path) {
            foreach ($this->usesOfAFunctionNamedIs($path) as [$line, $kind]) {
                if ($kind === 'declares') {
                    $found[] = substr($path, strlen($root) + 1) . ':' . $line . ' declares is()';
                }
            }
        }
        foreach (['src', 'tests'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                foreach ($this->usesOfAFunctionNamedIs($file->getPathname()) as [$line, $kind]) {
                    if ($kind === 'imports') {
                        $found[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $line . ' imports is()';
                    }
                }
            }
        }
        sort($found, SORT_NATURAL);

        $this->assertSame([], $found, 'PHP 8.6 deprecated functions named is(): declare it only in src/DSL/is.php (loaded below 8.6) and use equalTo()');
    }

    public function testObjectKeysRaiseNoDeprecation(): void
    {
        $deprecations = $this->collectDeprecations(function (): void {
            $this->exerciseObjectKeys();
        });

        $this->assertSame([], $deprecations, 'Deprecations raised on PHP ' . PHP_VERSION);
    }

    public function testObjectKeysKeepTheFormatOfSplObjectHash(): void
    {
        [$entity, $partitionId] = $this->exerciseObjectKeys();
        $id = $entity->getEntityId();
        $this->assertIsObject($id);

        $hash = sprintf('%016x%016x', spl_object_id($id), 0);
        $this->assertSame($hash, $entity->hashCode());
        $this->assertMatchesRegularExpression('/^partition-[0-9a-f]{32}$/', $partitionId);
        if (\PHP_VERSION_ID < 80600) {
            // The function only became deprecated in 8.6: below it, the text must be the same byte for byte.
            $this->assertSame(spl_object_hash($id), $entity->hashCode());
        }

        // An object and a scalar identifier with the number of that object stay two entities.
        $repository = new InMemoryRepository();
        $byObject = new ObjectIdEntity(new \stdClass());
        $byNumber = new ObjectIdEntity(spl_object_id($byObject->getEntityId()));
        $repository->put($byObject);
        $repository->put($byNumber);
        $this->assertCount(2, $repository->getAll());
    }

    public function testSourceTreeNeverCallsSplObjectHash(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $calls = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ));
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                    || strcasecmp(ltrim($token[1], '\\'), 'spl_object_hash') !== 0 || ($tokens[$i + 1] ?? null) !== '(') {
                    continue;
                }
                $previous = $tokens[$i - 1] ?? null;
                if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                    continue;
                }
                $calls[] = substr($file->getPathname(), strlen($src) + 1) . ':' . $token[2];
            }
        }
        sort($calls, SORT_NATURAL);

        $this->assertSame([], $calls, 'spl_object_hash() is deprecated since PHP 8.6: use Helpers\\ObjectHash::of(), which gives the same text');
    }

    /**
     * Builds a root with two partitions, replaces the first by an equivalent one (a detach and an
     * attach), lists every partition and walks every entity, with and without the DAG index.
     *
     * @return array{0: array<mixed>, 1: list<string>, 2: list<string>}
     */
    private function exercisePartitionGraph(): array
    {
        $root = PartitionRepository::create(new InMemoryRepository(), null, null, TaggedProbeEntity::class);
        $root->addPartition(Spec::property('tag', Spec::equalTo('a')))->put(new TaggedProbeEntity('a'));
        $root->addPartition(Spec::property('tag', Spec::equalTo('b')))->put(new TaggedProbeEntity('b'));
        $root->addPartition(Spec::property('tag', Spec::equalTo('a')));

        $partitions = $root->getAllPartitions();
        $tags = $this->tagsOf($root->iterateAllEntitiesSpecifiedBy(new AllEntitiesSpecification()));

        // Without the DAG index the walk is the recursive one, with its own set of visited nodes.
        $indexWasEnabled = PartitionRepository::isDagIndexEnabled();
        PartitionRepository::setDagIndexEnabled(false);
        try {
            $recursiveTags = $this->tagsOf($root->iterateAllEntitiesSpecifiedBy(new AllEntitiesSpecification()));
        } finally {
            PartitionRepository::setDagIndexEnabled($indexWasEnabled);
        }

        return [$partitions, $tags, $recursiveTags];
    }

    /**
     * Runs every path that gives a text to an object: the key of an entity with an object identifier in
     * a repository and across partitions, the id of a persistent partition over memory and hashCode().
     *
     * @return array{0: ObjectIdEntity, 1: string}
     */
    private function exerciseObjectKeys(): array
    {
        $entity = new ObjectIdEntity(new \stdClass());
        (new InMemoryRepository())->put($entity);

        $root = PartitionRepository::create(new InMemoryRepository(), null, null, ObjectIdEntity::class);
        $root->addPartition(Spec::property('tag', Spec::equalTo('a')))->put($entity);
        foreach ($root->iterateAllEntitiesSpecifiedBy(new AllEntitiesSpecification()) as $ignored) {
        }

        $partitionId = (new PersistentPartitionRepository(new InMemoryRepository()))->getRepositoryId();
        $entity->hashCode();

        return [$entity, $partitionId];
    }

    /**
     * @param iterable<TaggedProbeEntity> $entities
     * @return list<string>
     */
    private function tagsOf(iterable $entities): array
    {
        $tags = [];
        foreach ($entities as $entity) {
            $tags[] = $entity->tag;
        }
        sort($tags);

        return $tags;
    }

    /**
     * Runs a nested concurrent call inside a fiber, so the synchronizer records and then forgets the
     * depth of that fiber.
     *
     * @return array{depth: bool, nested: bool}
     */
    private function exerciseFiberDepth(ISynchronizer $sync): array
    {
        $seen = ['depth' => false, 'nested' => false];
        $fiber = new \Fiber(static function () use ($sync, &$seen): void {
            $sync->callConcurrently(static function () use ($sync, &$seen): void {
                $seen['depth'] = $sync->hasAcquiredPermit();
                $seen['nested'] = $sync->callConcurrently(static fn (): bool => true);
            });
        });
        $fiber->start();

        return $seen;
    }

    /**
     * @return list<string>
     */
    /**
     * @return list<string>
     */
    private function collectDeprecations(callable $work): array
    {
        $collected = [];
        set_error_handler(static function (int $errno, string $message, string $file = '', int $line = 0) use (&$collected): bool {
            $collected[] = $message . ' @ ' . basename($file) . ':' . $line;
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);
        try {
            $work();
        } finally {
            restore_error_handler();
        }
        return $collected;
    }

    /**
     * Absolute paths of the files Composer loads in every process that uses the library.
     *
     * @return list<string>
     */
    private function composerAutoloadFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $files = [];
        foreach ($composer['autoload']['files'] ?? [] as $relative) {
            $files[] = $root . '/' . $relative;
        }
        $this->assertNotSame([], $files, 'composer.json lists the files every process loads');

        return $files;
    }

    /**
     * Lines where the file declares a function named is() or imports one with `use function`
     * (single, grouped or aliased).
     *
     * @return list<array{0: int, 1: 'declares'|'imports'}>
     */
    private function usesOfAFunctionNamedIs(string $path): array
    {
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents($path)),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $named = static function ($token): bool {
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                return false;
            }
            $segments = explode('\\', $token[1]);

            return strtolower((string) end($segments)) === 'is';
        };

        $uses = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if ($token[0] === T_FUNCTION && $named($next)) {
                $uses[] = [$next[2], 'declares'];
            }
            if ($token[0] === T_USE && is_array($next) && $next[0] === T_FUNCTION) {
                for ($j = $i + 2; isset($tokens[$j]) && $tokens[$j] !== ';'; $j++) {
                    if ($named($tokens[$j])) {
                        $uses[] = [$tokens[$j][2], 'imports'];
                    }
                }
            }
        }

        return $uses;
    }
}
