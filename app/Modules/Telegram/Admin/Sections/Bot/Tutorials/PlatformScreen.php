<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Tutorials;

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
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Support\Limits;
use App\Support\Persian;
use App\Support\Validation;

/**
 * One device of «📚 آموزش‌ها» (the panels' platform card): whether customers see it — ⚠️ while it is on with no guide on
 * —, its kind, guides, premium emoji and place; the note shown above its guides; its guides in order, each a button to
 * its page (GuideScreen) with ⭐ for a featured one, and «➕ افزودن آموزش» (its title, then its page); and what the panel
 * does to it — a new name (a premium emoji at its start kept as the name's), the name's premium emoji, its kind, its note
 * (sent as a message, or as HTML code; emptied), the «فعال» switch (on or off as its button says), a place up or down,
 * and «🗑 حذف دستگاه», asked first with what goes with it. «➕ افزودن دستگاه» walks the new one — refused at once while the
 * shop has Limits::PLATFORMS —: its name, its kind, its note (may be skipped) — the draft the screen's state —, then one
 * POST. Each change starts from the shop's «آموزش» as the
 * panel answers it now.
 *
 * Actions: `new`, `nb` (the name again), `nk` (kind), `nkb` (the kinds again), `nsk` (no note: made) — the new one's
 * walk; then each with the id: `name`, `emo`, `note`, `noteh`, `gnew` (ask), `emx`, `ntx`, `tog` (1|0), `kind`, `kd`
 * (kind), `up` / `down` (its place from 1 as drawn: moved only from there), `del` (asks), `gone`. The answers: `new`, `nn` (the new one's note), `name`, `emo`, `note`,
 * `noteh`, `gnew`.
 */
final class PlatformScreen extends BaseScreen
{
    public const ID = 'tup';

    /** The new one's walk: its name, its kind, its note. */
    private const STEPS = 3;

    /** What the name's question says (the panel's hint). */
    private const NAME_HINT = 'همان‌طور که مشتری روی دکمه می‌بیند؛ مثلا «🤖 اندروید» یا «📺 تلویزیون». ' . TutorialsFmt::PREMIUM_NAME;

    /** What the note is, said where it is asked. */
    private const NOTE_HINT = 'متنی کوتاه که بالای آموزش‌های این دستگاه دیده می‌شود؛ مثلا «برای اندروید ۷ به بالا».';

    public function show(Admin $admin, array $args): View
    {
        $tree = TutorialsFmt::tree($admin);
        $platform = TutorialsFmt::platform($tree, self::id($args));
        if ($platform === null) {
            if (self::id($args) > 0) {
                $admin->notice('این دستگاه دیگر نیست.');
            }

            return $admin->open(TutorialsScreen::ID);
        }

        return $this->view($platform, TutorialsFmt::platforms($tree));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        switch ($action) {
            case 'new':
                $admin->forget(self::ID);
                // Said before the walk, not at its end.
                if (count(TutorialsFmt::platforms(TutorialsFmt::tree($admin))) >= Limits::PLATFORMS) {
                    $admin->alert(Tutorials::platformsFull());

                    return $admin->open(TutorialsScreen::ID);
                }

                return $this->askName($admin);
            case 'nb':
                return $this->askName($admin);
            case 'nk':
            case 'nkb':
                $draft = $this->draft($admin);
                if ($draft === null) {
                    return $admin->open(TutorialsScreen::ID);
                }
                $kind = PlatformKind::tryFrom($args[0] ?? '');
                if ($action === 'nkb' || $kind === null) {
                    return $this->kinds($admin, 0, is_string($draft['kind'] ?? null) ? $draft['kind'] : null);
                }
                $admin->remember(self::ID, ['draft' => ['kind' => $kind->value] + $draft]);

                return $this->askNote($admin);
            case 'nsk':
                return $this->create($admin, null);
        }

        $id = self::id($args);
        $platforms = TutorialsFmt::platforms(TutorialsFmt::tree($admin));
        $platform = CatalogFmt::find($platforms, $id);
        if ($platform === null) {
            return $this->show($admin, [(string) $id]);
        }
        $name = (string) ($platform['name'] ?? '');
        switch ($action) {
            case 'name':
                return $admin->ask((new Prompt('نام دستگاه', self::ID, 'name', [$id], Fmt::e(self::NAME_HINT), Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id)))
                    ->current($name)->example('🤖 اندروید')->limits(self::most(Tutorials::NAME_MAX)));
            case 'emo':
                return $admin->ask((new Prompt(
                    'ایموجی پرمیوم نام',
                    self::ID,
                    'emo',
                    [$id],
                    'یک ایموجی پرمیوم بفرستید: جای ایموجی اول نام می‌نشیند و ربات آن را پرمیوم نشان می‌دهد؛ روی دکمه به شکل آیکون. فقط وقتی دیده می‌شود که حسابی که ربات را در ' . Fmt::ltr('@BotFather') . ' ساخته تلگرام پرمیوم داشته باشد.',
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                ))->current(CatalogFmt::hasPremium(is_string($platform['emoji_id'] ?? null)), false));
            case 'emx':
                $admin->api->put("/tutorials/platforms/{$id}", ['name' => $name, 'emoji_id' => null]);
                $admin->notice('✅ ایموجی پرمیوم برداشته شد');
                break;
            case 'note':
            case 'noteh':
                return $this->askPlatformNote($admin, $platform, $action === 'noteh');
            case 'ntx':
                $admin->api->put("/tutorials/platforms/{$id}", ['name' => $name, 'note' => '']);
                $admin->notice('✅ یادداشت برداشته شد');
                break;
            case 'tog':
                if (!in_array($args[1] ?? null, ['1', '0'], true)) {
                    break;
                }
                $on = $args[1] === '1';
                $admin->api->patch("/tutorials/platforms/{$id}", ['is_active' => $on]);
                $admin->notice($on ? '✅ فعال شد' : Words::INACTIVE . ' شد');
                break;
            case 'kind':
                return $this->kinds($admin, $id, (string) ($platform['kind'] ?? ''), $name);
            case 'kd':
                $kind = PlatformKind::tryFrom($args[1] ?? '');
                if ($kind !== null) {
                    $admin->api->put("/tutorials/platforms/{$id}", ['name' => $name, 'kind' => $kind->value]);
                    $admin->notice('✅ نوع دستگاه: ' . $kind->label());
                }
                break;
            case 'up':
            case 'down':
                // Only from the place its button was drawn at: a second tap (a double tap, an older window) moves nothing
                // again, the row shown where it now is.
                $ids = self::stillAt($args, 1, CatalogFmt::placeOf($platforms, $id, static fn(array $row): bool => true)) ? CatalogFmt::moved($platforms, $id, $action === 'up' ? -1 : 1, static fn(array $row): bool => true) : null;
                if ($ids !== null) {
                    $admin->api->post('/tutorials/platforms/reorder', ['ids' => $ids]);
                    $admin->notice($action === 'up' ? Words::UP . ' یک جا بالاتر رفت' : Words::DOWN . ' یک جا پایین‌تر رفت');
                }
                break;
            case 'gnew':
                return $admin->ask((new Prompt('عنوان آموزش', self::ID, 'gnew', [$id], Fmt::e('معمولا نام برنامه‌ای که مشتری روی «' . $name . '» نصب می‌کند؛ مثلا v2rayNG یا Happ. ' . TutorialsFmt::PREMIUM_NAME), Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id)))
                    ->example('v2rayNG')->limits(self::most(Tutorials::TITLE_MAX)));
            case 'del':
                $guides = Json::rows($platform, 'guides');
                $media = array_sum(array_map(static fn(array $guide): int => count(Json::rows($guide, 'media')), $guides));

                return $admin->confirm(
                    'این دستگاه حذف شود؟',
                    Button::to(Words::yes('حذف شود', CatalogFmt::emoji(Words::DELETE)), self::ID, 'gone', $id),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id),
                    Fmt::e('«' . $name . '» حذف می‌شود.') . "\n" . Fmt::e(match (true) {
                        $guides === [] => 'این دستگاه آموزشی ندارد.',
                        default => Persian::number(count($guides)) . ' آموزش آن' . ($media > 0 ? ' با ' . Persian::number($media) . ' رسانه و فایل‌هایشان' : '') . ' هم حذف می‌شوند. این کار برگشت ندارد.',
                    }),
                    danger: true,
                );
            case 'gone':
                $admin->api->delete("/tutorials/platforms/{$id}");
                $admin->notice('🗑 دستگاه حذف شد');

                return $admin->open(TutorialsScreen::ID);
        }

        return $this->show($admin, [(string) $id]);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        if ($action === 'new') {
            return $this->named($admin, $answer);
        }
        if ($action === 'nn') {
            return $this->create($admin, TutorialsFmt::html($answer, false));
        }
        $id = self::id($args);
        $platform = TutorialsFmt::platform(TutorialsFmt::tree($admin), $id);
        if ($platform === null) {
            return $this->show($admin, [(string) $id]);
        }
        $name = (string) ($platform['name'] ?? '');
        switch ($action) {
            case 'name':
                $premium = CatalogFmt::premium($answer);
                // Left out, the server keeps its premium emoji while the name still starts with an emoji.
                $admin->api->put("/tutorials/platforms/{$id}", ['name' => $answer->text()] + ($premium !== null && $premium['leading'] ? ['emoji_id' => $premium['id']] : []));
                $admin->notice('✅ نام دستگاه ذخیره شد');
                break;
            case 'emo':
                $premium = CatalogFmt::premium($answer) ?? throw new ApiRefusal(422, 'یک ایموجی پرمیوم بفرستید؛ ایموجی معمولی پرمیوم نیست.');
                $admin->api->put("/tutorials/platforms/{$id}", ['name' => trim(CatalogFmt::withLeading($name, $premium['emoji'])), 'emoji_id' => $premium['id']]);
                $admin->notice('✅ ایموجی پرمیوم گذاشته شد');
                break;
            case 'note':
            case 'noteh':
                $admin->api->put("/tutorials/platforms/{$id}", ['name' => $name, 'note' => TutorialsFmt::html($answer, $action === 'noteh')]);
                $admin->notice('✅ یادداشت ذخیره شد');
                break;
            case 'gnew':
                $title = $answer->text();
                $guide = Json::part($admin->api->post('/tutorials/guides', ['platform_id' => $id, 'title' => $title, 'emoji_id' => CatalogFmt::nameEmoji($answer, $title, null), 'is_active' => true]), 'guide');
                $admin->notice('✅ آموزش اضافه شد؛ حالا متن، لینک‌ها و رسانه‌هایش را بگذارید');

                return $admin->open(GuideScreen::ID, Nav::SHOW, [(int) ($guide['id'] ?? 0)]);
        }

        return $this->show($admin, [(string) $id]);
    }

    /**
     * The new one's name read: refused here as the panel would (taken, too long) before the walk goes on, so its last
     * step is not where a name is refused; then its kind.
     *
     * @throws ApiRefusal
     */
    private function named(Admin $admin, Answer $answer): View
    {
        $name = $answer->text();
        if (mb_strlen($name) > Tutorials::NAME_MAX) {
            throw ApiRefusal::typed('name', Validation::tooLong('نام دستگاه', Tutorials::NAME_MAX));
        }
        foreach (TutorialsFmt::platforms(TutorialsFmt::tree($admin)) as $platform) {
            if (($platform['name'] ?? null) === $name) {
                throw ApiRefusal::typed('name', Tutorials::PLATFORM_TAKEN);
            }
        }
        $draft = $this->draft($admin) ?? [];
        $admin->remember(self::ID, ['draft' => ['name' => $name, 'emoji_id' => CatalogFmt::nameEmoji($answer, $name, null)] + $draft]);

        return $this->kinds($admin, 0, is_string($draft['kind'] ?? null) ? $draft['kind'] : null);
    }

    /**
     * The new one made from its draft and `$note`: one POST, switched on; its page after.
     *
     * @throws ApiRefusal
     */
    private function create(Admin $admin, ?string $note): View
    {
        $draft = $this->draft($admin);
        if ($draft === null) {
            return $admin->open(TutorialsScreen::ID);
        }
        $platform = Json::part($admin->api->post('/tutorials/platforms', [
            'name' => (string) $draft['name'],
            'emoji_id' => $draft['emoji_id'] ?? null,
            'kind' => $draft['kind'] ?? PlatformKind::Other->value,
            'note' => $note,
            'is_active' => true,
        ]), 'platform');
        $admin->forget(self::ID);
        $admin->notice('✅ دستگاه اضافه شد؛ حالا آموزش برنامه‌هایش را اضافه کنید');

        return $this->show($admin, [(string) ($platform['id'] ?? 0)]);
    }

    /**
     * The new one's draft (its name, premium emoji and kind so far); null for none — a walk ended, or never begun.
     *
     * @return array<string, mixed>|null
     */
    private function draft(Admin $admin): ?array
    {
        $draft = $admin->state(self::ID)['draft'] ?? null;

        return is_array($draft) && is_string($draft['name'] ?? null) ? $draft : null;
    }

    /** The new one's first step: its name — the one it has, when the walk came back to it. */
    private function askName(Admin $admin): View
    {
        $admin->here(TutorialsFmt::under('دستگاه تازه'));
        $prompt = (new Prompt('نام دستگاه', self::ID, 'new', [], '<i>' . Words::step(1, self::STEPS) . "</i>\n" . Fmt::e(self::NAME_HINT), Button::to(Words::CANCEL, TutorialsScreen::ID)))
            ->example('🤖 اندروید')->limits(self::most(Tutorials::NAME_MAX));
        $name = $this->draft($admin)['name'] ?? null;
        if (is_string($name)) {
            $prompt->current($name);
        }

        return $admin->ask($prompt);
    }

    /** The new one's last step: its note, which may be skipped («⏭ رد شدن»: made without one). */
    private function askNote(Admin $admin): View
    {
        $admin->here(TutorialsFmt::under('دستگاه تازه'));

        return $admin->ask(TutorialsFmt::htmlPrompt('یادداشت دستگاه (اختیاری)', self::ID, 'nn', [], false, null, Tutorials::NOTE_MAX, Button::to(Words::CANCEL, TutorialsScreen::ID), '<i>' . Words::step(3, self::STEPS) . "</i>\n" . Fmt::e(self::NOTE_HINT))
            ->ways(Button::to(Words::PREVIOUS_STEP, self::ID, 'nkb'), Button::to(Words::SKIP, self::ID, 'nsk')));
    }

    /**
     * A platform's note asked: as a message, its formatting kept — or as code (`$code`) —, emptied where it has one.
     *
     * @param array<string, mixed> $platform
     */
    private function askPlatformNote(Admin $admin, array $platform, bool $code): View
    {
        $id = (int) ($platform['id'] ?? 0);
        $note = is_string($platform['note'] ?? null) ? $platform['note'] : null;
        $prompt = TutorialsFmt::htmlPrompt('یادداشت دستگاه', self::ID, $code ? 'noteh' : 'note', [$id], $code, $note, Tutorials::NOTE_MAX, Button::to(Words::CANCEL, self::ID, Nav::SHOW, $id), Fmt::e(self::NOTE_HINT));
        if (!$code) {
            $prompt->choices(Button::to("🧾 ویرایش با کد \u{2068}HTML\u{2069}", self::ID, 'noteh', $id));
        }
        if ($note !== null) {
            $prompt->clearable(self::ID, 'ntx', $id);
        }

        return $admin->ask($prompt);
    }

    /**
     * The kinds to pick from — the one in force ✅ —: the new one's second step (`$id` 0), or platform `$name`'s kind.
     */
    private function kinds(Admin $admin, int $id, ?string $current, string $name = ''): View
    {
        $new = $id === 0;
        $view = View::make('🧭 نوع دستگاه', ...TutorialsFmt::under($new ? 'دستگاه تازه' : Fmt::bare($name)));
        if ($new) {
            $view->line('<i>' . Words::step(2, self::STEPS) . '</i>');
        }
        $view->line('مینی‌اپ دستگاه خود مشتری را اول نشان می‌دهد و آیکون هر دستگاه را از نوعش می‌کشد؛ مشتری نوع را به صورت متن نمی‌بیند.');
        $view->grid(2, ...array_map(
            static fn(PlatformKind $kind): Button => Button::to(($current === $kind->value ? Words::PICKED : '') . $kind->label(), self::ID, $new ? 'nk' : 'kd', ...($new ? [$kind->value] : [$id, $kind->value])),
            PlatformKind::cases(),
        ));
        if ($new) {
            return $view->row(Button::to(Words::PREVIOUS_STEP, self::ID, 'nb'))->row(Button::to(Words::CANCEL, TutorialsScreen::ID));
        }

        return $view->back(self::ID, Nav::SHOW, $id);
    }

    /**
     * @param array<string, mixed> $platform
     * @param list<array<string, mixed>> $platforms
     */
    private function view(array $platform, array $platforms): View
    {
        $id = (int) $platform['id'];
        $at = array_search($id, array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $platforms), true);
        $active = Json::on($platform, 'is_active');
        $guides = Json::rows($platform, 'guides');
        $on = count(array_filter($guides, static fn(array $guide): bool => Json::on($guide, 'is_active')));
        $premium = is_string($platform['emoji_id'] ?? null);
        $note = is_string($platform['note'] ?? null) ? $platform['note'] : '';
        $kind = PlatformKind::tryFrom((string) ($platform['kind'] ?? ''));

        $view = View::make(Icons::TUTORIALS . ' ' . (string) ($platform['name'] ?? ''), ...TutorialsFmt::under())
            ->card([
                'وضعیت' => Fmt::active($active),
                'نوع دستگاه' => Fmt::e($kind?->label() ?? (string) ($platform['kind'] ?? '')),
                'آموزش‌ها' => Fmt::number(count($guides)) . ' آموزش' . ($guides === [] ? '' : '، ' . Fmt::number($on) . ' فعال'),
                'ایموجی پرمیوم نام' => CatalogFmt::hasPremium($premium),
                'جایگاه' => $at === false ? null : CatalogFmt::place($at + 1, count($platforms)),
            ]);
        if (!$active) {
            $view->note('دستگاه غیرفعال از «📚 آموزش» مشتری کنار می‌رود؛ آموزش‌هایش می‌مانند.');
        } elseif ($on === 0) {
            $view->note('⚠️ این دستگاه آموزش فعالی ندارد و مشتری آن را نمی‌بیند؛ یک آموزش اضافه یا روشن کنید.');
        }
        // The note is Telegram HTML the panel checked: shown as customers read it.
        $view->section('📝 یادداشت')->line($note === '' ? '<i>ندارد. ' . Fmt::e(self::NOTE_HINT) . '</i>' : $note);
        $view->section('📖 آموزش‌ها');
        if ($guides === []) {
            $view->line('هنوز آموزشی ندارد. معمولا هر برنامه‌ای که مشتری روی این دستگاه نصب می‌کند، یک آموزش است.');
        }
        foreach ($guides as $guide) {
            $view->row(TutorialsFmt::guideButton($guide));
        }
        $view->row(Button::to(Words::add('آموزش'), self::ID, 'gnew', $id)->success())
            ->row(Button::to(Words::edit('نام دستگاه'), self::ID, 'name', $id)->primary(), TutorialsFmt::activeSwitch($active, self::ID, $id))
            ->row(Button::to(Words::edit('نوع دستگاه'), self::ID, 'kind', $id), Button::to(Words::edit('یادداشت'), self::ID, 'note', $id))
            ->row(Button::to(Words::edit('ایموجی پرمیوم'), self::ID, 'emo', $id), $premium ? Button::to('🚫 برداشتن ایموجی پرمیوم', self::ID, 'emx', $id) : null)
            ->row(
                $at !== false && $at > 0 ? Button::to(Words::UP . ' بالاتر', self::ID, 'up', $id, $at + 1) : null,
                $at !== false && $at < count($platforms) - 1 ? Button::to(Words::DOWN . ' پایین‌تر', self::ID, 'down', $id, $at + 1) : null,
            )
            ->row(Button::to(Words::DELETE . ' دستگاه', self::ID, 'del', $id)->danger());

        return $view->back(TutorialsScreen::ID);
    }

    /** «حداکثر ۶۴ کاراکتر». */
    private static function most(int $characters): string
    {
        return 'حداکثر ' . Persian::number($characters) . ' کاراکتر';
    }
}
