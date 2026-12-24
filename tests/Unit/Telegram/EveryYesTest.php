<?php

declare(strict_types=1);

namespace Tests\Unit\Telegram;

use App\Modules\Telegram\Admin\Sections\Owner\Words as Owner;
use App\Modules\Telegram\Admin\Sections\Sales\Sales;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Words;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * A yes is to exactly what was asked (the wiki's Internals-Telegram-Bot, «The window»): the way on of every confirmation in
 * the management — confirm(), and the questions with a note — either carries a mark of what it asked of (Button::about()),
 * or is listed here with why its row's id, or what the API holds it to, says it whole. Read off the source, so the next
 * screen's yes is asked the question too, whatever a test of its own forgets.
 */
final class EveryYesTest extends TestCase
{
    /** What asks: the method, and which of its arguments are ways on (from the first of them; the last way is the way out). */
    private const ASKS = [
        'confirm' => [1, 2],
        Sales::class . '::choose' => [4, null],
        Owner::class . '::withNote' => [3, 5],
    ];

    /** The yeses without a mark, by screen and action: why none is needed. */
    private const SAYS_IT_WHOLE = [
        // The API is told what the button showed, and refuses another (409, or 422 of a quote).
        'pyv:cxn' => 'the status asked in, held by the API (expected_status)',
        'pyv:cxg' => 'the status asked in, held by the API (expected_status)',
        'pyv:rfn' => 'the refund\'s fingerprint, held by the API',
        'pyv:rfg' => 'the refund\'s fingerprint, held by the API',
        'sbv:den' => 'the quote\'s fingerprint, held by the API',
        'sbv:deg' => 'the quote\'s fingerprint, held by the API',
        'sbv:dek' => 'the quote\'s fingerprint, held by the API',
        'sbv:dex' => 'the quote\'s fingerprint, held by the API',
        'sbv:der' => 'the quote\'s fingerprint; asks once more',
        'sbv:dea' => 'asks the amount',
        'pmr:gone' => 'the list it was asked of, held by the API',
        'ppu:go' => 'the version, held by the API',
        'ppi:go' => 'the import and its phase, looked at first',
        // The moment the question was shown is the subject itself.
        'pyx:aln' => 'the receipts that had come by the moment it carries',
        'pyx:alg' => 'the receipts that had come by the moment it carries',
        // Only a receipt in review is rejected, and a payment has one receipt.
        'pyv:non' => 'the payment\'s one receipt, while in review',
        'pyv:nog' => 'the payment\'s one receipt, while in review',
        // The state it sets rides on the button, and what it means is the same whatever changed since.
        'sw:t' => 'the switch and its state',
        'ch:join' => 'the rule and its state',
        'h:bot' => 'the switch and its state',
        'fxc:on' => 'the currency and its state',
        '*:e' => 'a settings card\'s switch and its state (SettingsScreen::turn())',
        'usv:bs' => 'the customer and the standing',
        'usv:rs' => 'the customer and the role',
        'ba:set' => 'the customer; the role they have is looked at first',
        'usa:tfy' => 'the customer\'s one two-factor sign-in, off',
        'usa:soy' => 'the customer, every device whatever they are',
        'sbv:din' => 'the service, off',
        'sbv:dig' => 'the service, off',
        'sbv:mvg' => 'the service and the server it goes to',
        'sbv:trg' => 'the service and the customer it goes to',
        'agv:susw' => 'the agent, selling stopped',
        'agv:susn' => 'the agent, selling stopped',
        'agv:revw' => 'the agent, no longer one',
        'agv:revn' => 'the agent, no longer one',
        'agrv:nw' => 'the request, while it waits',
        'agrv:nn' => 'the request, while it waits',
        'agt:nw' => 'the draft of this chat; its note is asked next',
        'pmcg:tgy' => 'the group off the card: never to more than it said',
        'ppw:onn' => 'every bot\'s webhook set',
        'ppw:offf' => 'every bot\'s webhook gone',
        'brv:cancelled' => 'the run, stopped where it is',
        'brv:unpinned' => 'the run\'s pins off',
        'mgv:stopped' => 'the gift, stopped where it is',
        'svg:stopped' => 'the grant, stopped where it is',
        'svm:cancelled' => 'the move, stopped where it is',
        'svm:rescued' => 'the move, in rescue',
        'rfav:clrd' => 'the alert',
        'tkv:ropd' => 'the ticket, opened: any rating of it goes',
        'tu:dfd' => 'what the shop lacks of the defaults, nothing replaced',
        'tu:cmd' => 'what the shop lacks of the main one\'s, nothing replaced; once',
        // The row alone goes, and nothing with it that the question could have counted otherwise — or the API refuses.
        'chv:gone' => 'the channel',
        'kbb:deld' => 'the button',
        'txe:deld' => 'the emoji off the list',
        'tum:gone' => 'the one item',
        'ctv:gone' => 'the category; its plans stay',
        'cst:gone' => 'the tier',
        'plv:gone' => 'the plan; one sold since is refused',
        'goi:gone' => 'the one gift of the offer',
        'agkv:gone' => 'the level; one with agents since is refused',
        'pmcv:gone' => 'the card; one paid to since is refused',
        'pmv:gone' => 'the method; one paid with since is refused',
        'svv:gone' => 'the server; one with services since is refused',
        'ppio:gone' => 'the report',
        'ol:dropped' => 'the account',
        'rvv:gone' => 'the review',
        // The questions several screens share: a form's draft put aside (Owner\Words::discard()), which is this chat's own —
        // and one of the marketing's rows (Marketing\Words::deletion()), which takes nothing given or sold with it.
        '*:gone' => 'this chat\'s draft, or the one row',
        // The chat's own draft: nothing but the window the yes is in changes it.
        'ple:gone' => 'this chat\'s draft',
        'plc:vy' => 'this chat\'s draft, and the currency',
    ];

    public function testEveryYesCarriesWhatItWasAskedOrIsListedWithWhyItNeedsNoMark(): void
    {
        $bare = [];
        $marked = 0;
        foreach (self::yeses() as $yes => [$where, $carries]) {
            $marked += (int) $carries;
            if (!$carries && !isset(self::SAYS_IT_WHOLE[$yes])) {
                $bare[] = "{$yes} ({$where})";
            }
        }

        self::assertSame([], $bare, 'a yes that says nothing of what it was asked: give it Button::about() — and its action Admin::stillAbout() —, or say here why its button says it whole');
        self::assertGreaterThan(20, $marked, 'the marks are still found as they are written');
    }

    public function testNoYesIsListedThatIsGoneOrCarriesAMark(): void
    {
        $yeses = self::yeses();
        $stale = array_filter(array_keys(self::SAYS_IT_WHOLE), static fn(string $yes): bool => ($yeses[$yes][1] ?? true) === true);

        self::assertSame([], array_values($stale), 'listed for nothing');
    }

    /**
     * Every way on of a confirmation, by its screen and action: where it is written, and whether it is about something.
     *
     * @return array<string, array{string, bool}>
     */
    private static function yeses(): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/app/Modules/Telegram/Admin', \FilesystemIterator::SKIP_DOTS)) as $entry) {
            $file = (string) $entry;
            if (!str_ends_with($file, '.php')) {
                continue;
            }
            $nodes = (new NodeTraverser(new NameResolver()))->traverse($parser->parse((string) file_get_contents($file)) ?? []);
            $finder = new NodeFinder();
            $class = $finder->findFirstInstanceOf($nodes, Class_::class)?->namespacedName?->toString();
            foreach ($finder->find($nodes, static fn($node): bool => $node instanceof MethodCall || $node instanceof StaticCall) as $call) {
                assert($call instanceof MethodCall || $call instanceof StaticCall);
                foreach (self::waysOn($call) as $way) {
                    foreach (self::buttons($way) as [$button, $about]) {
                        $yes = self::routeOf($button, (string) $class);
                        if ($yes !== null) {
                            $found[$yes] = [basename($file) . ':' . $button->getStartLine(), $about && ($found[$yes][1] ?? true)];
                        }
                    }
                }
            }
        }

        return $found;
    }

    /** @return list<Expr> The buttons that go on, of a call that asks (ASKS) */
    private static function waysOn(MethodCall|StaticCall $call): array
    {
        $name = $call->name instanceof Identifier ? $call->name->toString() : '';
        $asks = self::ASKS[$call instanceof MethodCall ? $name : ($call->class instanceof Name ? $call->class->toString() : '') . '::' . $name] ?? null;
        if ($asks === null) {
            return [];
        }

        return array_values(array_map(static fn(Arg $arg): Expr => $arg->value, array_filter(array_slice($call->args, $asks[0], $asks[1] === null ? null : $asks[1] - $asks[0]), static fn($arg): bool => $arg instanceof Arg)));
    }

    /** @return list<array{StaticCall, bool}> Each Button::to() written in `$way`, and whether about() is called on it */
    private static function buttons(Expr $way): array
    {
        $finder = new NodeFinder();
        $about = [];
        foreach ($finder->findInstanceOf([$way], MethodCall::class) as $call) {
            if ($call->name instanceof Identifier && $call->name->toString() === 'about') {
                $on = $finder->findFirst([$call->var], static fn($node): bool => self::isButton($node));
                $about[] = $on === null ? 0 : spl_object_id($on);
            }
        }

        $buttons = [];
        foreach ($finder->find([$way], static fn($node): bool => self::isButton($node)) as $button) {
            assert($button instanceof StaticCall);
            $buttons[] = [$button, in_array(spl_object_id($button), $about, true)];
        }

        return $buttons;
    }

    private static function isButton(mixed $node): bool
    {
        return $node instanceof StaticCall && $node->class instanceof Name && $node->class->toString() === Button::class && $node->name instanceof Identifier && $node->name->toString() === 'to';
    }

    /** The button's «screen:action»; null for a way out («✖️ انصراف», or one that names no action: the screen shown). */
    private static function routeOf(StaticCall $button, string $class): ?string
    {
        $args = array_values(array_filter($button->args, static fn($arg): bool => $arg instanceof Arg));
        $label = $args[0]->value ?? null;
        $screen = $args[1]->value ?? null;
        $action = $args[2]->value ?? null;
        if ($label instanceof ClassConstFetch && $label->class instanceof Name && $label->class->toString() === Words::class && $label->name instanceof Identifier && $label->name->toString() === 'CANCEL') {
            return null;
        }
        if (!$action instanceof String_ || $action->value === 'show') {
            return null;
        }
        // «*»: a question several screens share, its screen an argument.
        $id = $screen instanceof ClassConstFetch && $screen->class instanceof Name ? constant(($screen->class->toString() === 'self' ? $class : $screen->class->toString()) . '::' . ($screen->name instanceof Identifier ? $screen->name->toString() : '')) : null;

        return (is_string($id) ? $id : '*') . ':' . $action->value;
    }
}
