<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Helpers\InstrumentationUtils;
use Antevemus\ASpecification\Spec;
use Antevemus\ASpecification\Tests\Support\SelfListingSpecification;
use Antevemus\ASpecification\Tests\Support\TaggedProbeEntity;
use PHPUnit\Framework\TestCase;

/**
 * SpecificationTreeDumpTest - InstrumentationUtils::dumpSpecificationTree() prints the whole tree.
 *
 * BUG-20261218-TQK3 (#81): the dump only went down into a composite holding a property named
 * $specifications, read by reflection, and only AbstractCompositeSpecification has one. And, Or, Not,
 * JointDenial (nor) and Property, the fluent DSL included, printed their root alone. The dump now walks
 * ICompositeSpecification::getSpecifications(), the contract every composite fulfils.
 *
 * - testEveryCompositeShowsItsChildren, testFluentDslTreeIsWalkedToTheLeaves: reproduction, red before
 *   the fix.
 * - testLeavesAndIndentKeepTheirFormat: regression, green before and after.
 * - testACycleIsMarkedInsteadOfWalkedAgain: regression, a malformed composite that lists itself.
 * - testDumpReadsNoPropertyByReflection: regression guard over the source of the dump.
 *
 * The anonymous root of specify() is printed by its base (BUG-20261219-HUVE, InstrumentationClassNamesTest).
 */
final class SpecificationTreeDumpTest extends TestCase
{
    public function testEveryCompositeShowsItsChildren(): void
    {
        $this->assertSame(
            "- AndSpecification\n  - GreaterThanSpecification\n  - EqualSpecification\n",
            InstrumentationUtils::dumpSpecificationTree(Spec::allOf(Spec::greaterThan(18), Spec::equalTo('ADMIN')))
        );
        $this->assertSame(
            "- OrSpecification\n  - OrSpecification\n    - GreaterThanSpecification\n    - EqualSpecification\n  - EqualSpecification\n",
            InstrumentationUtils::dumpSpecificationTree(Spec::anyOf(Spec::greaterThan(18), Spec::equalTo('A'), Spec::equalTo('B')))
        );
        $this->assertSame(
            "- NotSpecification\n  - EqualSpecification\n",
            InstrumentationUtils::dumpSpecificationTree(Spec::not(Spec::equalTo('X')))
        );
        $this->assertSame(
            "- JointDenialSpecification\n  - EqualSpecification\n  - EqualSpecification\n",
            InstrumentationUtils::dumpSpecificationTree(Spec::nor(Spec::equalTo('X'), Spec::equalTo('Y')))
        );
        $this->assertSame(
            "- PropertySpecification\n  - AlwaysTrueSpecification\n  - GreaterThanSpecification\n",
            InstrumentationUtils::dumpSpecificationTree(Spec::property('age', Spec::greaterThan(18)))
        );
        // The initial indent moves every line of the tree.
        $this->assertSame(
            "    - NotSpecification\n      - EqualSpecification\n",
            InstrumentationUtils::dumpSpecificationTree(Spec::not(Spec::equalTo('X')), 2)
        );
    }

    public function testFluentDslTreeIsWalkedToTheLeaves(): void
    {
        $spec = Spec::specify(TaggedProbeEntity::class)
            ->where('tag', Spec::equalTo('a'))
            ->and('tag', Spec::notEqual('b'));

        // The root of specify() is an anonymous class: its base and "@anonymous", without the NUL byte and
        // the path of the file PHP puts in its name (BUG-20261219-HUVE).
        $dump = InstrumentationUtils::dumpSpecificationTree($spec);

        $this->assertSame(
            "- AndSpecification\n"
            . "  - AndSpecification\n"
            . "    - AbstractCompositeSpecification@anonymous\n"
            . "    - PropertySpecification\n"
            . "      - AbstractCompositeSpecification@anonymous\n"
            . "      - EqualSpecification\n"
            . "  - PropertySpecification\n"
            . "    - AbstractCompositeSpecification@anonymous\n"
            . "    - NotEqualSpecification\n",
            $dump
        );
    }

    public function testLeavesAndIndentKeepTheirFormat(): void
    {
        $this->assertSame("- EqualSpecification\n", InstrumentationUtils::dumpSpecificationTree(Spec::equalTo(1)));
        $this->assertSame("  - EqualSpecification\n", InstrumentationUtils::dumpSpecificationTree(Spec::equalTo(1), 1));

        $empty = InstrumentationUtils::dumpSpecificationTree(Spec::specify(TaggedProbeEntity::class));
        $this->assertSame("- AbstractCompositeSpecification@anonymous\n", $empty, 'an empty specify() has no child');
    }

    public function testACycleIsMarkedInsteadOfWalkedAgain(): void
    {
        $spec = new SelfListingSpecification(Spec::equalTo(1), Spec::equalTo(2));

        $this->assertSame(
            "- SelfListingSpecification\n  - SelfListingSpecification (cycle)\n",
            InstrumentationUtils::dumpSpecificationTree($spec)
        );
    }

    public function testDumpReadsNoPropertyByReflection(): void
    {
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents(dirname(__DIR__, 2) . '/src/Helpers/InstrumentationUtils.php')),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        // Body of every named method of the file.
        $bodies = [];
        foreach ($tokens as $i => $token) {
            $name = $tokens[$i + 1] ?? null;
            if (!is_array($token) || $token[0] !== T_FUNCTION || !is_array($name)) {
                continue;
            }
            for ($j = $i; isset($tokens[$j]) && $tokens[$j] !== '{' && $tokens[$j] !== ';'; $j++);
            if (($tokens[$j] ?? null) !== '{') {
                continue;
            }
            $body = [];
            for ($depth = 0; isset($tokens[$j]); $j++) {
                $t = $tokens[$j];
                if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($t === '}' && --$depth === 0) {
                    break;
                }
                $body[] = $t;
            }
            $bodies[strtolower($name[1])] = $body;
        }

        // dumpSpecificationTree() and every self:: or static:: method it reaches.
        $found = [];
        $queue = ['dumpspecificationtree'];
        $seen = [];
        while ($queue !== []) {
            $method = array_shift($queue);
            if (isset($seen[$method])) {
                continue;
            }
            $seen[$method] = true;
            $this->assertArrayHasKey($method, $bodies);
            foreach ($bodies[$method] as $k => $t) {
                if (!is_array($t) || !in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)) {
                    continue;
                }
                $word = strtolower(ltrim($t[1], '\\'));
                if (in_array($word, ['reflectionobject', 'reflectionproperty', 'getproperty', 'hasproperty', 'getproperties'], true)) {
                    $found[] = $method . '():' . $t[2] . ' ' . $t[1];
                }
                $operator = $bodies[$method][$k - 1] ?? null;
                $owner = $bodies[$method][$k - 2] ?? null;
                if (is_array($operator) && $operator[0] === T_DOUBLE_COLON && is_array($owner)
                    && in_array(strtolower($owner[1]), ['self', 'static'], true) && isset($bodies[$word])) {
                    $queue[] = $word;
                }
            }
        }

        $this->assertSame([], $found, 'the dump walks ICompositeSpecification::getSpecifications(), never a property read by reflection');
    }
}
