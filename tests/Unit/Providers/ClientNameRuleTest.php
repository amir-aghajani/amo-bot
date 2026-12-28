<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Enums\NameProblem;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * What a panel takes as a client's name: why it would refuse one (length, characters, two separators side by side), and
 * the shop's own name made to fit — characters dropped, runs cut, cut to the longest, padded to the shortest.
 */
final class ClientNameRuleTest extends TestCase
{
    public function testAPanelThatSaysNothingTakesAnyNameButAnEmptyOne(): void
    {
        $any = (new Capabilities())->names;

        self::assertNull($any->problem('Ali Reza__#1'));
        self::assertSame(NameProblem::Length, $any->problem(''));
        self::assertSame('Ali Reza__#1', $any->fit('Ali Reza__#1'));
    }

    public function testEachProblemIsNamedFirstByLengthThenCharactersThenRuns(): void
    {
        $rule = new ClientNameRule(min: 3, max: 8, characters: 'a-z0-9_-', separatorRuns: false);

        self::assertSame(
            [null, NameProblem::Length, NameProblem::Length, NameProblem::Characters, NameProblem::Runs],
            [$rule->problem('ali_1'), $rule->problem('al'), $rule->problem('ali_12345'), $rule->problem('Ali_1'), $rule->problem('ali-_1')],
        );
        self::assertNull((new ClientNameRule(min: 3, max: 3))->problem('علی'), 'its length counted in characters, not bytes');
    }

    public function testALineBreakAfterANameIsNoCharacterOfIt(): void
    {
        self::assertSame(NameProblem::Characters, (new ClientNameRule(characters: 'a-z0-9'))->problem("ali\n"));
    }

    public function testFittingDropsCutsAndPads(): void
    {
        $rule = new ClientNameRule(min: 3, max: 8, characters: 'a-z0-9_-', separatorRuns: false);

        self::assertSame('li__1', (new ClientNameRule(characters: 'a-z0-9_'))->fit('Ali__1'), 'only what is not taken goes');
        self::assertSame(['li_1', 'ali_reza', '007', 'a_b'], [$rule->fit('Ali__1'), $rule->fit('ali_reza_long'), $rule->fit('7'), $rule->fit('a_-_b')]);
        self::assertTrue($rule->allows($rule->fit('X.@-_')), 'whatever goes in, what comes out is taken');
    }

    /** A panel of lower-case names alone (Guard's) gets the shop's names lowered, never their capitals dropped. */
    public function testALowerCasePanelGetsNamesLoweredBeforeAnythingIsDropped(): void
    {
        $rule = new ClientNameRule(min: 3, max: 30, characters: 'a-z0-9_', lowercase: true);

        self::assertSame(['amir_1', 'user_7', 'alireza_2', '007'], [$rule->fit('Amir_1'), $rule->fit('USER_7'), $rule->fit('Ali-Reza_2'), $rule->fit('7')]);
        self::assertSame(NameProblem::Characters, $rule->problem('Amir_1'), 'a name it would refuse is still refused as it is');
        self::assertNull($rule->problem('amir_1'));
    }

    /**
     * An SSH panel makes a Linux account of the name and sets its password: under the shop's own prefix no name a buyer
     * chooses is an account the server already has.
     */
    public function testAPanelWithAPrefixTakesNoNameWithoutIt(): void
    {
        $rule = new ClientNameRule(min: 3, max: 12, characters: 'a-z0-9_', lowercase: true, prefix: 'xp_');

        self::assertNull($rule->problem('xp_amir_1'));
        self::assertSame(NameProblem::Characters, $rule->problem('ubuntu'), 'an account of the server');
        self::assertSame(NameProblem::Characters, $rule->problem('amir_xp_1'), 'the prefix is where the name begins');
        self::assertSame(NameProblem::Length, $rule->problem('xp_amir_12345'), 'counted with its prefix');

        self::assertSame('xp_ubuntu', $rule->fit('Ubuntu'));
        self::assertSame('xp_4242_1', $rule->fit('4242_1'), 'a digit first is no trouble behind it');
        self::assertSame('xp_amir_1', $rule->fit('xp_amir_1'), 'never twice');
        self::assertSame('xp_amir_1234', $rule->fit('amir_123456789'), 'cut with its prefix kept');
        self::assertSame('xp_', $rule->fit(''), 'nothing left of it: the prefix alone is long enough here');
        self::assertSame('ab0', (new ClientNameRule(min: 3, prefix: 'ab'))->fit(''), 'padded after it');
        self::assertSame('007', (new ClientNameRule(min: 3))->fit('7'), 'and before the name on a panel without one, as ever');
        foreach (['Ubuntu', '4242_1', 'root', '', 'ROOT__1'] as $name) {
            self::assertNull($rule->problem($rule->fit($name)), "what it makes of «{$name}» is a name it takes");
        }

        self::assertSame(['xp_ali', 'xp_ali'], [$rule->led('ali'), $rule->led('xp_ali')]);
        self::assertSame('ali', (new ClientNameRule())->led('ali'), 'a panel without one');
        self::assertSame(['ali', 'ali', 'xp'], [$rule->bare('xp_ali'), $rule->bare('ali'), $rule->bare('xp')]);
        self::assertSame([9, 12, null], [$rule->room(), (new ClientNameRule(max: 12))->room(), (new ClientNameRule())->room()], 'what is left to fill after it');
    }

    /** A prefix that ends in a separator, on a panel that takes no two of them side by side. */
    public function testAPrefixMakesNoRunWithTheNameBehindIt(): void
    {
        $rule = new ClientNameRule(characters: 'a-z0-9_-', separatorRuns: false, prefix: 'xp_');

        self::assertSame(['xp_7', 'xp_ali', 'xp_ali_1'], [$rule->fit('-7'), $rule->fit('_-ali'), $rule->fit('xp_-ali__1')]);
    }

    /** Whatever goes in — a word cut in two by one taken out, other alphabets, a line break —, under any rule a panel may have. */
    public function testEveryNameMadeToFitIsOneTheRuleTakesAndFitsAsItIs(): void
    {
        $random = new Randomizer(new Mt19937(7));
        $parts = ['xp_', 'XP_', 'root', 'ROOT', 'ro', 'ot', '_', '-', '.', '@', 'a', 'Z', '7', 'ali', 'علی', '۱', '🙂', ' ', "\n", "\xff", 'xp', 'ab', 'oo', '0', 'İ'];
        foreach ([null, 'xp_', 'ab'] as $prefix) {
            foreach ([null, 4, 15, 32] as $max) {
                foreach ([1, 3] as $min) {
                    foreach ([true, false] as $runs) {
                        foreach ([true, false] as $lowercase) {
                            foreach ([[], ['root'], ['root', 'oo']] as $without) {
                                $rule = new ClientNameRule($min, $max, $lowercase ? 'a-z0-9_-' : 'A-Za-z0-9_.@-', $runs, $lowercase, $prefix, $without);
                                for ($i = 0; $i < 30; $i++) {
                                    $name = implode('', array_map(static fn(): string => $parts[$random->getInt(0, count($parts) - 1)], range(0, $random->getInt(0, 12))));
                                    $fit = $rule->fit($name);
                                    $case = json_encode([$name, $fit, $rule], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                                    self::assertNull($rule->problem($fit), (string) $case);
                                    self::assertSame($fit, $rule->fit($fit), (string) $case);
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /** X-Panel's device count leaves out every session whose line holds "root": no name may hold it. */
    public function testAPanelTakesNoNameThatHoldsAWordItMayNot(): void
    {
        $rule = new ClientNameRule(min: 3, max: 32, characters: 'a-z0-9_', lowercase: true, prefix: 'xp_', without: ['root']);

        self::assertSame(NameProblem::Characters, $rule->problem('xp_root'));
        self::assertSame(NameProblem::Characters, $rule->problem('xp_groot_1'), 'anywhere in it');
        self::assertNull($rule->problem('xp_rot_1'));

        self::assertSame('xp_g_1', $rule->fit('Groot_1'), 'taken out, in any case');
        self::assertSame('xp_', $rule->fit('rooroott'), 'and what closing the gap makes of it');
        self::assertSame('xp_amir_1', $rule->fit('amir_1'));
        self::assertNull((new ClientNameRule(without: ['root']))->problem('amir'), 'a rule without a prefix judges the whole name');
        self::assertSame(NameProblem::Characters, (new ClientNameRule(without: ['root']))->problem('ROOT'));
    }
}
