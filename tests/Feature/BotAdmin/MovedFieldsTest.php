<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Security\Encrypter;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use App\Modules\Telegram\Admin\Sections\Marketing\Form\FormScreen as MarketingForm;
use App\Modules\Telegram\Admin\Sections\Marketing\Form\Step;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\DescribedForm;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\FormScreen as OwnerForm;
use App\Modules\Telegram\Admin\Sections\Panel\Forms\DraftForm;
use App\Modules\Telegram\Admin\Sections\Panel\Forms\DraftScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Session\ChatSession;
use App\Modules\Telegram\Session\SessionStore;
use App\Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;

/**
 * A form a chat has open while an update adds a field to it, ahead of the others: a button drawn before, and the answer
 * to a question asked before, still set the field they named — in each of the three forms the management draws. A number,
 * as buttons drawn before 0.13.0 carry, is still read as a place.
 */
final class MovedFieldsTest extends BotTestCase
{
    /** Whether the update that adds a field to each form is in. */
    public static bool $grown = false;

    private User $manager;

    private ?ChatSession $session = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::$grown = false;

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->manager = $this->owner();
    }

    /** @return iterable<string, array{string}> */
    public static function forms(): iterable
    {
        yield 'a driver\'s form (Owner\Forms\FormScreen)' => ['driver'];
        yield 'a form saved whole (Panel\Forms\DraftScreen)' => ['whole'];
        yield 'a wizard (Marketing\Form\FormScreen)' => ['wizard'];
    }

    #[DataProvider('forms')]
    public function testAButtonAndAnAnswerSetTheFieldTheyNamedThoughAFieldWasPutAheadOfIt(string $kind): void
    {
        $form = $this->form($kind);
        $card = $form->act($this->update(), 'start', []);

        // Asked before the update, answered after it.
        $ask = $this->button($card, '✏️ دوم');
        $form->act($this->update(), $ask['action'], $ask['args']);
        self::$grown = true;
        $card = $form->input($this->update(), ...$this->waiting(), answer: new Answer($this->message('پاسخ', chat: self::OWNER), $this->service(BotApi::class)));
        self::assertStringContainsString('دوم: <b>پاسخ</b>', $card->text());
        self::assertStringContainsString('اول: <b>—</b>', $card->text());

        // Drawn before the update, tapped after it.
        self::$grown = false;
        $switch = $this->button($form->show($this->update(), []), '▶️ روشن کردن «سوم»');
        self::$grown = true;
        $form->act($this->update(), $switch['action'], $switch['args']);
        self::assertStringContainsString('سوم: <b>🟢 روشن</b>', $form->show($this->update(), [])->text());

        self::$grown = false;
        $form->act($this->update(), $ask['action'], ['1']);
        self::assertStringContainsString('دوم', $this->asked(), 'a place, as an older button has it');
        $form->act($this->update(), $ask['action'], ['nothing']);
        $form->act($this->update(), $ask['action'], []);
        self::assertStringContainsString('دوم', $this->asked(), 'a button that names no field asks none');
    }

    /** The form of `$kind`: «اول», «دوم» and the switch «سوم» — once grown, a new field ahead of them. */
    private function form(string $kind): BaseScreen
    {
        $crypt = $this->service(Encrypter::class);

        return match ($kind) {
            'driver' => new class ($crypt) extends OwnerForm {
                protected function screen(): string
                {
                    return 'zz';
                }

                protected function form(Admin $admin, array $state): DescribedForm
                {
                    return new DescribedForm([
                        ...(MovedFieldsTest::$grown ? [DescribedForm::field('fresh', 'text', 'تازه')] : []),
                        DescribedForm::field('first', 'text', 'اول'),
                        DescribedForm::field('second', 'text', 'دوم'),
                        DescribedForm::field('third', 'toggle', 'سوم', default: false),
                    ], $this->crypt);
                }

                protected function title(array $state): string
                {
                    return 'فرم';
                }

                protected function path(array $state): array
                {
                    return [];
                }

                protected function leave(Admin $admin, array $state): View
                {
                    return View::make('بیرون');
                }

                protected function save(Admin $admin, array $state, DescribedForm $form): View
                {
                    return View::make('ذخیره');
                }

                protected function action(Admin $admin, string $action, array $args, array $state, DescribedForm $form): View
                {
                    return $action === 'start' ? $this->begin($admin, ['key' => 7, 'stored' => []], $this->form($admin, []), walk: false) : parent::action($admin, $action, $args, $state, $form);
                }
            },
            'whole' => new class ($crypt) extends DraftScreen {
                protected function screen(): string
                {
                    return 'zz';
                }

                protected function form(Admin $admin): DraftForm
                {
                    return DraftForm::fixed([
                        ...(MovedFieldsTest::$grown ? [DraftForm::field('fresh', 'text', 'تازه')] : []),
                        DraftForm::field('first', 'text', 'اول'),
                        DraftForm::field('second', 'text', 'دوم'),
                        DraftForm::field('third', 'toggle', 'سوم', default: false),
                    ], []);
                }

                protected function title(): string
                {
                    return 'فرم';
                }

                protected function path(): array
                {
                    return [];
                }

                protected function parent(): string
                {
                    return Screens::HOME;
                }

                protected function submit(Admin $admin, array $payload, ?array $opened): void {}
            },
            default => new class extends MarketingForm {
                protected function screen(): string
                {
                    return 'zz';
                }

                protected function title(int $id, array $draft): string
                {
                    return 'فرم';
                }

                protected function path(): array
                {
                    return [];
                }

                protected function steps(Admin $admin): array
                {
                    return [
                        ...(MovedFieldsTest::$grown ? [Step::text('fresh', 'تازه')] : []),
                        Step::text('first', 'اول'),
                        Step::text('second', 'دوم'),
                        Step::toggle('third', 'سوم'),
                    ];
                }

                protected function blank(Admin $admin): array
                {
                    return ['first' => null, 'second' => null, 'third' => false];
                }

                protected function back(int $id): array
                {
                    return [Screens::HOME, Nav::SHOW, []];
                }

                protected function body(array $draft): array
                {
                    return $draft;
                }

                protected function store(Admin $admin, int $id, array $body): array
                {
                    return [];
                }

                protected function done(Admin $admin, array $row, bool $created): View
                {
                    return View::make('ذخیره');
                }

                public function act(Admin $admin, string $action, array $args): View
                {
                    return $action === 'start' ? $this->begin($admin, 0, $this->blank($admin), false) : parent::act($admin, $action, $args);
                }
            },
        };
    }

    /** One update of the owner's, as a screen sees it. */
    private function update(): Admin
    {
        $seat = $this->service(AdminSeats::class)->of($this->manager) ?? self::fail('No seat.');
        $ctx = new Context($this->tap(Nav::to('zz'), chat: self::OWNER), $this->service(BotApi::class), $this->manager, $this->session ??= $this->service(SessionStore::class)->load(self::OWNER));

        return new Admin($ctx, $seat, $this->service(PanelBridge::class)->for($seat), $this->service(Screens::class));
    }

    /** @return array{action: string, args: list<string>} The button of `$view` so labelled */
    private function button(View $view, string $label): array
    {
        foreach (array_merge(...$view->keyboard()['inline_keyboard']) as $button) {
            if (($button['text'] ?? null) === $label) {
                $data = Nav::parse($button['callback_data'] ?? null) ?? self::fail('No button of a screen.');

                return ['action' => $data['action'], 'args' => $data['args']];
            }
        }
        self::fail("No «{$label}».");
    }

    /** @return array{0: string, 1: list<string>} Where the answer waited for goes */
    private function waiting(): array
    {
        $prompt = $this->session?->get('adm_prompt') ?? self::fail('Nothing asked.');

        return [$prompt['action'], $prompt['args']];
    }

    private function asked(): string
    {
        return (string) ($this->session?->get('adm_prompt')['question'] ?? '');
    }
}
