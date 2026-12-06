<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Customers;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Catalog\CatalogFmt;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Services\CustomerGroups;
use App\Support\Persian;
use App\Support\Validation;

/**
 * «👫 گروه‌های کاربران» (the users page's «گروه‌ها» section): the admin's customer groups in their order, how many over
 * them, each a button with its members counted, «🤝 همکار» marked (agent prices) and «🔗 با زیرمجموعه‌ها» (its members'
 * referrals join it) — their emoji alone beside a long name (label()) —, opening the group's own screen (GroupScreen);
 * and «➕ افزودن گروه» — its name typed (one too long or taken refused at its question, as a rename's is), «همکار» and
 * «زیرمجموعه‌ها هم عضو شوند» switched on the form, then one POST.
 *
 * The panel lists every group at once (no pages): this screen pages them itself. Actions: `page` (n), `add` (the name
 * asked; `new` for a new group, else the draft's again), `ap` (1|0: the draft's «همکار» on or off), `rf` (1|0: its
 * «زیرمجموعه‌ها هم عضو شوند»), `make` (added). Answers: `name`.
 */
final class GroupsScreen extends BaseScreen
{
    public const ID = 'ug';

    public const TITLE = Icons::GROUPS . ' گروه‌های کاربران';

    /**
     * What a «همکار» group's members pay, in the panel's words (group-form.tsx's agentPricingHint()): an agent's shop has
     * no agents to be like.
     */
    public static function partner(Admin $admin): string
    {
        return $admin->seat->shop()->isMain() ? 'مشتری‌های این گروه مثل نماینده‌ها قیمت نماینده پلن‌ها را می‌پردازند.' : 'مشتری‌های این گروه قیمت نماینده پلن‌ها را می‌پردازند.';
    }

    /** The group switch that takes its members' referrals in (`with_referrals`), as the panel's form names it. */
    public const REFERRALS = 'زیرمجموعه‌ها هم عضو شوند';

    /** Who joins a group that takes its members' referrals in (CustomerGroups), in the panel's words, shorter. */
    public const REFERRALS_HINT = 'کسی که با لینک یا کد دعوت یکی از اعضا ثبت‌نام کند عضو می‌شود، و مشتری‌ای که در گروه می‌گذارید زیرمجموعه‌هایش را، تا آخر زنجیره، با خودش می‌آورد؛ بیرون آوردن کسی زیرمجموعه‌هایش را بیرون نمی‌آورد. مدیران ربات و نماینده‌ها این‌طور عضو نمی‌شوند و کسی هم از راه آن‌ها نمی‌آید.';

    /** A new group's draft, none: its name unasked, both switches off. */
    private const NO_DRAFT = ['name' => null, 'partner' => false, 'referrals' => false];

    /** What a group's name is for, as the panel's form says. */
    public const NAME_HINT = 'فقط برای شما؛ مشتری آن را نمی‌بیند. پیام همگانی را می‌شود فقط برای یک گروه فرستاد.';

    /**
     * The sections the group screens are under, then `$more`: «مدیریت › فروشگاه › …».
     *
     * @return list<string>
     */
    public static function under(string ...$more): array
    {
        return [Words::ROOT, 'فروشگاه', ...array_values($more)];
    }

    /**
     * A group's name asked: its value now (a rename, a draft's again), an example and the panel's bound.
     *
     * @param list<int|string> $args
     */
    public static function nameQuestion(string $screen, string $action, array $args, ?string $now): Prompt
    {
        $prompt = (new Prompt('نام گروه', $screen, $action, $args, self::NAME_HINT))
            ->example('VIP')
            ->limits('تا ' . Persian::number(CustomerGroups::NAME_MAX) . ' نویسه');

        return $now === null || $now === '' ? $prompt : $prompt->current($now);
    }

    public function show(Admin $admin, array $args): View
    {
        $groups = Customer::groups($admin);
        [$shown, $page, $pages] = View::slice($groups, (int) ($admin->state(self::ID)['page'] ?? 1));

        $view = View::make(self::TITLE, ...self::under())->total(count($groups), 'گروه');
        if ($groups === []) {
            $view->line()->line('هنوز گروهی ندارید.');
        }
        foreach ($shown as $group) {
            $view->row(Button::to(self::label($group), GroupScreen::ID, Nav::SHOW, Customer::int($group, 'id')));
        }
        $view->row(Button::to(Words::add('گروه'), self::ID, 'add', 'new')->success());

        return $view->pager($page, $pages, self::ID, 'page')
            ->help('مشتری‌ها را برای خودتان دسته کنید — ' . Fmt::ltr('VIP') . '، همکاران، یک کمپین —؛ پیام همگانی را می‌شود فقط برای یک گروه فرستاد. مشتری را از صفحه خودش، «' . Icons::GROUPS . ' گروه‌ها»، در گروه بگذارید.' . "\n" . Icons::AGENTS . ' گروه «همکار»: ' . self::partner($admin) . "\n" . Icons::REFERRALS . ' «' . self::REFERRALS . '»: ' . self::REFERRALS_HINT)
            ->back(CatalogFmt::HUB)
            ->refresh(self::ID);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        switch ($action) {
            case 'page':
                $admin->remember(self::ID, ['page' => self::page($args)]);
                break;
            case 'add':
                if (($args[0] ?? '') === 'new') {
                    $admin->remember(self::ID, self::NO_DRAFT);
                }
                $name = $admin->state(self::ID)['name'] ?? null;

                return $admin->ask(self::nameQuestion(self::ID, 'name', [], is_string($name) ? $name : null));
            case 'ap':
            case 'rf':
                $draft = $admin->state(self::ID);
                if (is_string($draft['name'] ?? null)) {
                    $admin->remember(self::ID, [$action === 'ap' ? 'partner' : 'referrals' => ($args[0] ?? '') === '1']);

                    return $this->draft($admin);
                }
                break;
            case 'make':
                $draft = $admin->state(self::ID);
                if (!is_string($draft['name'] ?? null)) {
                    break;
                }
                $group = $admin->api->post('/customer-groups', ['name' => $draft['name'], 'agent_pricing' => Json::on($draft, 'partner'), 'with_referrals' => Json::on($draft, 'referrals')])['group'] ?? [];
                $admin->remember(self::ID, self::NO_DRAFT);
                $admin->notice('✅ گروه اضافه شد');

                return $admin->open(GroupScreen::ID, Nav::SHOW, [is_array($group) ? Customer::int($group, 'id') : 0]);
        }

        return $this->show($admin, []);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        if ($action !== 'name') {
            return $this->show($admin, []);
        }
        $name = $answer->text();
        self::nameTaken($admin, $name);
        $draft = $admin->state(self::ID);
        $admin->remember(self::ID, ['name' => $name, 'partner' => Json::on($draft, 'partner'), 'referrals' => Json::on($draft, 'referrals')]);

        return $this->draft($admin);
    }

    /**
     * A new group's name refused at its question as the panel refuses it (CustomerGroups::validate()) — past its length,
     * or another group's already (case aside, as MySQL compares it) —, not first at «✔️ ساختن», which the panel still
     * checks: a name taken meanwhile.
     *
     * @throws ApiRefusal 422 under `name`, the question still waiting
     */
    private static function nameTaken(Admin $admin, string $name): void
    {
        if (mb_strlen($name) > CustomerGroups::NAME_MAX) {
            throw ApiRefusal::typed('name', Validation::tooLong('نام گروه', CustomerGroups::NAME_MAX));
        }
        foreach (Customer::groups($admin) as $group) {
            if (mb_strtolower(Customer::text($group, 'name') ?? '') === mb_strtolower($name)) {
                throw ApiRefusal::typed('name', CustomerGroups::TAKEN);
            }
        }
    }

    /**
     * A group as a button — after `$mark` (a switch's tick) its name, its members, «همکار» marked and a group its members'
     * referrals join — within a button's most (Button::LABEL_MOST): the marks in words while they fit beside the whole
     * name, else their emoji alone (the help says which is which), the name cut to what is left; the members always whole.
     *
     * @param array<string, mixed> $group
     */
    public static function label(array $group, string $mark = ''): string
    {
        $name = Customer::text($group, 'name') ?? '';
        $marks = array_filter([
            Json::on($group, 'agent_pricing') ? [Icons::AGENTS, 'همکار'] : null,
            Json::on($group, 'with_referrals') ? [Icons::REFERRALS, 'با زیرمجموعه‌ها'] : null,
        ]);
        $members = ' · ' . Fmt::plain(Fmt::number(Customer::members($group))) . ' نفر';
        $tail = $members . implode('', array_map(static fn(array $flag): string => ' · ' . $flag[0] . ' ' . $flag[1], $marks));
        if (mb_strlen($mark . $name . $tail) > Button::LABEL_MOST) {
            $tail = $members . implode('', array_map(static fn(array $flag): string => ' · ' . $flag[0], $marks));
        }

        return $mark . Fmt::name($name, Button::LABEL_MOST - mb_strlen($mark . $tail)) . $tail;
    }

    /** The new group said once more: its name and its two switches as a card, the switches to flip, «✔️ ساختن». */
    private function draft(Admin $admin): View
    {
        $draft = $admin->state(self::ID);
        $partner = Json::on($draft, 'partner');
        $referrals = Json::on($draft, 'referrals');

        return View::make(Words::add('گروه'), ...self::under(Fmt::bare(self::TITLE)))
            ->transient()
            ->card([
                'نام گروه' => Fmt::e(is_string($draft['name'] ?? null) ? $draft['name'] : ''),
                'همکار' => Fmt::onOff($partner),
                self::REFERRALS => Fmt::onOff($referrals),
            ])
            ->note('همکار: ' . self::partner($admin))
            ->note(self::REFERRALS . ': ' . self::REFERRALS_HINT)
            ->tiles(Button::to(Words::turn(!$partner, 'همکار'), self::ID, 'ap', $partner ? 0 : 1), Button::to(Words::turn(!$referrals, self::REFERRALS), self::ID, 'rf', $referrals ? 0 : 1))
            ->row(Button::to(Words::CREATE, self::ID, 'make')->success())
            ->row(Button::to(Words::edit('نام'), self::ID, 'add'), Button::to(Words::CANCEL, self::ID));
    }
}
