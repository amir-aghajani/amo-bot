<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Forms;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Owner\Words as OwnerWords;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\DescribedScreen;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * A draft of a described form (DescribedForm) as a management screen — a server's connection, a payment method —: a new
 * one walks its fields one by one (the basic ones, «⏭ رد شدن» for those that may stay as they are), each question saying
 * the value now, an example and the limits, and offering the field emptied or put back as it comes; then — as an edit
 * opens at once — the summary before it is saved: every field shown with its value in one card, a button each saying
 * what it does (a switch the state a tap sets, «✏️ …» the rest), the advanced ones behind «⚙️ تنظیمات پیشرفته», and one
 * save: the whole form in one API call, as the panel saves it. Its one way out: «⬅️ بازگشت» while nothing is changed,
 * else «🗑 کنار گذاشتن», asked first. A form the API refuses (422) is said under the card, field by field, and the draft
 * stays — one on a row someone else saved since it was opened with «🔄 دیدن نسخه تازه» in the save's place: the form anew.
 *
 * State (the screen's): `key` (the row edited; 0 for a new one), `driver`, `draft`, `initial`, `stored` (the row's
 * values as the API presents them; null for a new one), `opened` (the row's `updated_at` then: opened()), `walk` (the
 * field being asked, while walking), `adv`, `errors`, `probe` (a screen's own answer to show: a connection test).
 *
 * Actions, a field named by its API name (DescribedFields::place()): `e` (field: edited), `c` (field, n: its choice n),
 * `t` (field, 0/1: switched), `p` (field, n: its preset n typed), `s` (field: skipped in the walk), `x` (field: cleared —
 * a kept secret emptied), `k` (field: a secret's kept one again), `df` (field: back to its default), `sum` (the walk
 * ended), `adv` (1/0: the advanced fields shown or hidden), `save`, `quit` (the way out — an older window's
 * «⬅️ بازگشت», a walk's «✖️ انصراف» —: a changed draft asked first), `gone` (the draft dropped).
 */
abstract class FormScreen extends DescribedScreen
{
    /** The longest choice label laid two a row: more is cut on a phone's half row. */
    private const HALF_ROW = 20;

    /** A walk's way straight to the summary. */
    private const SUMMARY = '📋 خلاصه';

    /** The fields behind a fold on the card: its section's heading and the button that opens it. */
    private const ADVANCED = Icons::SETTINGS . ' تنظیمات پیشرفته';

    /**
     * The draft's form — its driver's described fields, with the screen's own —; null when it has none any more.
     *
     * @param array<string, mixed> $state
     */
    abstract protected function form(Admin $admin, array $state): ?DescribedForm;

    /**
     * The card's title (plain text, with its emoji).
     *
     * @param array<string, mixed> $state
     */
    abstract protected function title(array $state): string;

    /**
     * @param array<string, mixed> $state
     * @return list<string> The sections it is in.
     */
    abstract protected function path(array $state): array;

    /**
     * Where the form is left for: the row's page (an edit), the picker (a new one).
     *
     * @param array<string, mixed> $state
     */
    abstract protected function leave(Admin $admin, array $state): View;

    /**
     * Save the draft — one API call — and what to show after; a refusal propagates (FormScreen says a 422 under its
     * fields).
     *
     * @param array<string, mixed> $state
     * @throws ApiRefusal
     */
    abstract protected function save(Admin $admin, array $state, DescribedForm $form): View;

    /**
     * The save button's words.
     *
     * @param array<string, mixed> $state
     */
    protected function saveLabel(array $state): string
    {
        return self::isNew($state) ? Words::CREATE : Words::SAVE;
    }

    /**
     * Whether the draft may be saved as it stands (a grant that reaches no service is not): the save button with it.
     *
     * @param array<string, mixed> $state
     */
    protected function ready(array $state): bool
    {
        return true;
    }

    /**
     * Lines over the fields (the driver's notes).
     *
     * @param array<string, mixed> $state
     */
    protected function intro(View $view, Admin $admin, array $state): void {}

    /**
     * What the form is for, at length (HTML: a driver's description): folded away under the card, first of its help —
     * the fields' hints after it.
     *
     * @param array<string, mixed> $state
     */
    protected function folded(array $state): string
    {
        return '';
    }

    /**
     * Lines and buttons under the fields (a connection test and its answer).
     *
     * @param array<string, mixed> $state
     */
    protected function extra(View $view, Admin $admin, array $state): void {}

    /**
     * An action of the screen's own (starting a draft, a test): the card again by default — the screen it is left for
     * while no draft is open.
     *
     * @param list<string> $args
     * @param array<string, mixed> $state
     * @throws ApiRefusal
     */
    protected function action(Admin $admin, string $action, array $args, array $state, DescribedForm $form): View
    {
        return isset($state['draft']) ? $this->card($admin, $state, $form) : $this->leave($admin, $state);
    }

    /**
     * Start a draft from `$state` (`key`, `driver`, `stored` and the screen's own): walking a new one's fields, or its card.
     *
     * @param array<string, mixed> $state
     */
    protected function begin(Admin $admin, array $state, DescribedForm $form, bool $walk): View
    {
        $stored = Json::object($state, 'stored');
        $state['draft'] = $form->draft($stored);
        $state['initial'] = $state['draft'];
        $state['walk'] = $walk ? self::next($form, $state['draft'], -1) : null;
        $state += ['adv' => false, 'errors' => [], 'probe' => null];
        $admin->forget($this->screen());
        $admin->remember($this->screen(), $state);

        return $state['walk'] === null ? $this->card($admin, $state, $form) : $this->edit($admin, $state, $form, (int) $state['walk']);
    }

    public function show(Admin $admin, array $args): View
    {
        $state = $admin->state($this->screen());
        $form = isset($state['draft']) ? $this->form($admin, $state) : null;

        return $form === null ? $this->leave($admin, $state) : $this->card($admin, $state, $form);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $state = $admin->state($this->screen());
        $form = isset($state['draft']) ? $this->form($admin, $state) : null;
        if ($form === null) {
            return $this->action($admin, $action, $args, $state, new DescribedForm([], $this->crypt));
        }
        $index = DescribedForm::place($form->fields, $args) ?? -1;
        $field = $form->shown(self::draftOf($state))[$index] ?? null;
        $name = $field === null ? '' : DescribedForm::name($field);

        switch ($action) {
            case 'e':
                return $field === null ? $this->card($admin, $state, $form) : $this->edit($admin, $state, $form, $index);
            case 'c':
                $value = $field === null ? null : DescribedForm::values($field)[self::id($args, 1)] ?? null;

                return $value === null ? $this->card($admin, $state, $form) : $this->changed($admin, $state, $form, $index, [$name => $value]);
            case 't':
                return $field === null || ($field['type'] ?? null) !== 'toggle' ? $this->card($admin, $state, $form) : $this->changed($admin, $state, $form, $index, [$name => self::id($args, 1) === 1]);
            case 'p':
                $preset = $field === null ? null : ((array) ($field['presets'] ?? []))[self::id($args, 1)] ?? null;

                return is_array($preset) ? $this->changed($admin, $state, $form, $index, [$name => (string) ($preset['value'] ?? '')]) : $this->card($admin, $state, $form);
            case 's':
                return $index < 0 ? $this->card($admin, $state, $form) : $this->changed($admin, $state, $form, $index, []);
            case 'x':
                if ($field === null) {
                    break;
                }

                return $this->changed($admin, $state, $form, $index, DescribedForm::isSecret($field) ? [$name => '', 'clear_' . $name => true] : [$name => '']);
            case 'k':
                return $field === null ? $this->card($admin, $state, $form) : $this->changed($admin, $state, $form, $index, [$name => '', 'clear_' . $name => false]);
            case 'df':
                $default = $field === null ? null : self::defaultOf($field);

                return $default === null ? $this->card($admin, $state, $form) : $this->changed($admin, $state, $form, $index, [$name => $default]);
            case 'sum':
                $state['walk'] = null;
                $admin->remember($this->screen(), ['walk' => null]);

                return $this->card($admin, $state, $form);
            case 'adv':
                $state['adv'] = self::id($args) === 1;
                $admin->remember($this->screen(), ['adv' => $state['adv']]);

                return $this->card($admin, $state, $form);
            case 'save':
                try {
                    return $this->save($admin, $state, $form);
                } catch (ApiRefusal $refusal) {
                    return $this->refused($admin, $state, $form, $refusal);
                }
            case 'quit':
            case 'gone':
                // The way out — an older window's «⬅️ بازگشت» or a walk's «✖️ انصراف» too: a changed draft asked first.
                if ($action === 'quit' && self::edited($state)) {
                    return OwnerWords::discard($admin, $this->screen(), self::isNew($state));
                }
                $admin->forget($this->screen());

                return $this->leave($admin, $state);
            default:
                return $this->action($admin, $action, $args, $state, $form);
        }

        return $this->card($admin, $state, $form);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $state = $admin->state($this->screen());
        $form = isset($state['draft']) ? $this->form($admin, $state) : null;
        if ($form === null) {
            return $this->leave($admin, $state);
        }
        $draft = self::draftOf($state);
        $index = DescribedForm::place($form->fields, $args) ?? -1;
        $field = $form->shown($draft)[$index] ?? null;
        if ($action !== 'v' || $field === null) {
            return $this->card($admin, $state, $form);
        }

        return $this->changed($admin, $state, $form, $index, $form->read($field, $answer, $draft));
    }

    /**
     * The draft as it stands: every field shown with its value — a refusal under the field it names —, a button each.
     *
     * @param array<string, mixed> $state
     */
    protected function card(Admin $admin, array $state, DescribedForm $form): View
    {
        $view = View::make($this->title($state), ...$this->path($state));
        $this->intro($view, $admin, $state);
        $draft = self::draftOf($state);
        $stored = Json::object($state, 'stored');
        $errors = is_array($state['errors'] ?? null) ? $state['errors'] : [];
        $shown = $form->shown($draft);
        $names = array_map(DescribedForm::name(...), $shown);
        foreach ($errors as $name => $messages) {
            if (!in_array((string) $name, $names, true)) {
                foreach ((array) $messages as $message) {
                    $view->line('⚠️ ' . Fmt::e(is_scalar($message) ? (string) $message : ''));
                }
            }
        }

        $advanced = array_filter($shown, static fn(array $field): bool => ($field['advanced'] ?? false) === true);
        $open = ($state['adv'] ?? false) === true;
        $facts = ['basic' => [], 'more' => []];
        $buttons = ['basic' => [], 'more' => []];
        $refused = [];
        $hints = [];
        foreach ($shown as $index => $field) {
            $deep = isset($advanced[$index]);
            if ($deep && !$open) {
                continue;
            }
            $part = $deep ? 'more' : 'basic';
            $name = DescribedForm::name($field);
            $label = DescribedForm::label($field);
            $facts[$part][$label] = $form->display($field, $draft, $stored);
            $hints[] = self::helpOf($label, $field) ?? '';
            if ($form->moved($field, $draft, $stored) && is_string($field['moved'] ?? null)) {
                $refused[] = Fmt::refused($label, $field['moved']);
            }
            foreach ((array) ($errors[$name] ?? []) as $message) {
                $refused[] = Fmt::refused($label, is_scalar($message) ? (string) $message : '');
            }
            // A switch's button carries the value it sets: a stale card or a second tap never flips it back.
            $on = ($draft[$name] ?? false) === true;
            $buttons[$part][] = ($field['type'] ?? null) === 'toggle'
                ? Button::to(Words::turn(!$on, $label), $this->screen(), 't', $name, $on ? 0 : 1)
                : Button::to(Words::edit($label), $this->screen(), 'e', $name);
        }
        $view->card($facts['basic']);
        if ($facts['more'] !== []) {
            $view->section(self::ADVANCED)->card($facts['more']);
        }
        if ($refused !== []) {
            $view->line()->lines(...$refused);
        }
        $changed = self::edited($state);
        if (!self::isNew($state) && $changed) {
            $view->line()->line('<b>' . Words::UNSAVED . '</b>');
        }

        $view->tiles(...$buttons['basic']);
        if ($advanced !== []) {
            $view->row(Button::to(($open ? '▴ ' : '▾ ') . self::ADVANCED . Fmt::badge(count($advanced)), $this->screen(), 'adv', $open ? 0 : 1));
        }
        $view->tiles(...$buttons['more']);
        $this->extra($view, $admin, $state);
        $main = match (true) {
            // Someone else saved it since: this draft is never saved over theirs.
            isset($errors['updated_at'], $state['opened']) => Button::to(Words::SEE_FRESH, $this->screen(), 'edit', (int) $state['key']),
            $this->ready($state) => Button::to($this->saveLabel($state), $this->screen(), 'save')->success(),
            default => null,
        };
        OwnerWords::wayOut($view, $this->screen(), $changed, $main)
            ->help(implode("\n\n", array_filter([$this->folded($state), ...$hints], static fn(string $part): bool => $part !== '')));

        return $view;
    }

    /**
     * A refusal of the draft: a 422's messages under the fields they name, said in a popup too; any other propagates.
     *
     * @param array<string, mixed> $state
     * @throws ApiRefusal
     */
    protected function refused(Admin $admin, array $state, DescribedForm $form, ApiRefusal $refusal): View
    {
        if ($refusal->status !== 422 || $refusal->errors === []) {
            throw $refusal;
        }
        $state['errors'] = $refusal->errors;
        $state['walk'] = null;
        $admin->remember($this->screen(), ['errors' => $refusal->errors, 'walk' => null]);
        $admin->alert($refusal->lines($form->labels()));

        return $this->card($admin, $state, $form);
    }

    /**
     * @param array<string, mixed> $state
     */
    protected static function isNew(array $state): bool
    {
        return (int) ($state['key'] ?? 0) === 0;
    }

    /**
     * What an edit's save sends beside the form: when the row was last saved as the form was opened on it (`opened`), for
     * the API to refuse it once anyone has saved it since (OpenedRow). Nothing for a new row, nor for a draft begun before
     * it was kept.
     *
     * @param array<string, mixed> $state
     * @return array{updated_at?: string}
     */
    protected static function opened(array $state): array
    {
        return isset($state['opened']) ? ['updated_at' => (string) $state['opened']] : [];
    }

    /**
     * Whether the draft of `$state` is no longer what it started as: its way out asks first.
     *
     * @param array<string, mixed> $state
     */
    protected static function edited(array $state): bool
    {
        return self::draftOf($state) !== self::draftOf(['draft' => $state['initial'] ?? []]);
    }

    /**
     * The draft of `$state`.
     *
     * @param array<string, mixed> $state
     * @return array<string, string|bool>
     */
    protected static function draftOf(array $state): array
    {
        $draft = [];
        foreach ((array) ($state['draft'] ?? []) as $name => $value) {
            $draft[(string) $name] = is_bool($value) ? $value : (is_scalar($value) ? (string) $value : '');
        }

        return $draft;
    }

    /**
     * A field changed (or passed by, in a walk): kept in the draft — any refusal of it and the last answer forgotten —,
     * then the walk's next field, or the card.
     *
     * @param array<string, mixed> $state
     * @param array<string, string|bool> $changes
     */
    private function changed(Admin $admin, array $state, DescribedForm $form, int $index, array $changes): View
    {
        $state['draft'] = array_replace(self::draftOf($state), $changes);
        $errors = is_array($state['errors'] ?? null) ? $state['errors'] : [];
        foreach (array_keys($changes) as $name) {
            unset($errors[$name]);
        }
        $state['errors'] = $errors;
        $state['probe'] = null;
        if (($state['walk'] ?? null) !== null) {
            $state['walk'] = self::next($form, $state['draft'], $index);
        }
        $admin->remember($this->screen(), ['draft' => $state['draft'], 'errors' => $errors, 'probe' => null, 'walk' => $state['walk'] ?? null]);

        return ($state['walk'] ?? null) !== null ? $this->edit($admin, $state, $form, (int) $state['walk']) : $this->card($admin, $state, $form);
    }

    /**
     * Field `$index` asked: a switch (the card's own button sets it at a tap) or a choice among buttons, the rest typed —
     * with what it holds now, and in a walk the way past it.
     *
     * @param array<string, mixed> $state
     */
    private function edit(Admin $admin, array $state, DescribedForm $form, int $index): View
    {
        $draft = self::draftOf($state);
        $stored = Json::object($state, 'stored');
        $field = $form->shown($draft)[$index] ?? null;
        if ($field === null) {
            return $this->card($admin, $state, $form);
        }
        $name = DescribedForm::name($field);
        $walking = ($state['walk'] ?? null) !== null;
        $type = (string) ($field['type'] ?? 'text');

        $hint = [];
        if (is_string($field['hint'] ?? null) && $field['hint'] !== '') {
            $hint[] = Fmt::e($field['hint']);
        }
        if ($form->moved($field, $draft, $stored) && is_string($field['moved'] ?? null)) {
            $hint[] = '⚠️ ' . Fmt::e($field['moved']);
        }

        if ($type === 'toggle' || $type === 'choice') {
            $view = View::make(DescribedForm::label($field), ...[...$this->path($state), Fmt::bare($this->title($state))]);
            $view->lines(...$hint);
            $on = ($draft[$name] ?? false) === true;
            $choices = $type === 'toggle'
                ? [Button::to(($on ? Words::PICKED : '') . 'روشن', $this->screen(), 't', $name, 1), Button::to(($on ? '' : Words::PICKED) . 'خاموش', $this->screen(), 't', $name, 0)]
                : array_map(fn(int $n, string $value): Button => Button::to((($draft[$name] ?? '') === $value ? Words::PICKED : '') . (DescribedForm::option($field, $value) ?? $value), $this->screen(), 'c', $name, $n), array_keys(DescribedForm::values($field)), DescribedForm::values($field));
            // Two a row only while each label fits half a phone's row: a longer one would be cut where choices differ
            // («تتر روی شبکه ترون (TRC20)»).
            $short = max([0, ...array_map(static fn(Button $choice): int => mb_strlen($choice->label), $choices)]) <= self::HALF_ROW;
            $view->grid($short && (count($choices) > 4 || count($choices) === 2) ? 2 : 1, ...$choices);
            if ($walking) {
                // The walk's way out is its typed steps' «✖️ انصراف»: a «⬅️ بازگشت» here would read as a step back, yet drop
                // the draft.
                return $view->row(Button::to(Words::SKIP, $this->screen(), 's', $name), Button::to(self::SUMMARY, $this->screen(), 'sum'))
                    ->row(Button::to(Words::CANCEL, $this->screen(), 'quit'));
            }

            return $view->back($this->screen());
        }

        $kept = is_array($stored[$name] ?? null) && (($stored[$name]['set'] ?? false) === true);
        $secret = DescribedForm::isSecret($field);
        $value = is_string($draft[$name] ?? null) ? (string) $draft[$name] : '';
        if ($secret) {
            if ($kept) {
                $hint[] = 'برای عوض کردنش، مقدار تازه را بفرستید.';
            }
            $hint[] = Words::SECRET_READ;
        }
        if ($type === 'premium_emoji') {
            $hint[] = 'یک ایموجی پرمیوم بفرستید؛ شکل معمولی همان ایموجی هم اول نام گذاشته می‌شود.';
        }
        if ($type === 'list') {
            $hint[] = 'عددها را با فاصله یا «،» جدا کنید.';
        }

        $prompt = new Prompt(
            DescribedForm::label($field),
            $this->screen(),
            'v',
            [$name],
            implode("\n", $hint),
            $walking ? Button::to(Words::CANCEL, $this->screen(), 'quit') : Button::to(Words::CANCEL, $this->screen(), Nav::SHOW),
            file: $type === 'premium_emoji',
        );
        $prompt->secret($secret)->example(self::exampleOf($field))->limits(self::limitsOf($field));
        // The value now: a secret only whether one is kept (never the draft's, typed or sealed), a premium emoji whether it
        // has one; a number in Persian digits (never a port's: `ltr`), any other as typed — to copy. Nothing yet, nothing said.
        if ($secret || $type === 'premium_emoji') {
            if ($kept || $value !== '' || ($draft['clear_' . $name] ?? false) === true) {
                $prompt->current(Fmt::plain($form->display($field, $draft, $stored)), false);
            }
        } elseif ($value !== '') {
            $prompt->current(in_array($type, ['number', 'decimal', 'amount'], true) && ($field['ltr'] ?? false) !== true ? Fmt::digits(str_replace('.', '٫', $value)) : $value);
        }
        $choices = [];
        foreach ((array) ($field['presets'] ?? []) as $n => $preset) {
            if (is_array($preset)) {
                $choices[] = Button::to((string) ($preset['label'] ?? ''), $this->screen(), 'p', $name, (int) $n);
            }
        }
        if ($secret) {
            if ($kept && ($value !== '' || ($draft['clear_' . $name] ?? false) === true)) {
                $choices[] = Button::to('↩️ همان قبلی بماند', $this->screen(), 'k', $name);
            }
            if ($kept && ($field['required'] ?? false) !== true && ($draft['clear_' . $name] ?? false) !== true) {
                $prompt->clearable($this->screen(), 'x', $name);
            }
            if (!$kept && $value !== '') {
                $prompt->clearable($this->screen(), 'k', $name);
            }
        } else {
            if (!$walking && $value !== '' && ($field['required'] ?? false) !== true) {
                $prompt->clearable($this->screen(), 'x', $name);
            }
            $this->resettable($prompt, $field, $name, $value);
        }
        // The walk's ways on, a row of their own: past this field — a required one too while it holds a value already (a
        // default: a method's label) — and straight to the summary.
        if ($walking) {
            $prompt->ways(
                DescribedForm::optional($field) || $value !== '' ? Button::to(Words::SKIP, $this->screen(), 's', $name) : null,
                Button::to(self::SUMMARY, $this->screen(), 'sum'),
            );
        }

        return $admin->ask($prompt->choices(...$choices));
    }

    /**
     * The walk's next field after `$after`: a basic one shown, that a walk asks.
     *
     * @param array<string, string|bool> $draft
     */
    private static function next(DescribedForm $form, array $draft, int $after): ?int
    {
        foreach ($form->shown($draft) as $index => $field) {
            if ($index > $after && ($field['advanced'] ?? false) !== true && ($field['walk'] ?? true) !== false) {
                return $index;
            }
        }

        return null;
    }
}
