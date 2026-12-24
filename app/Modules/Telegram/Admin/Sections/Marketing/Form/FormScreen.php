<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\Form;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * A panel's create/edit dialog as a wizard in the bot. A new one is walked through a field (Step) at a time, each step a
 * question — its title — with where the walk is («گام ۲ از ۶» and a bar), the field's hint, its value now when it has
 * one, and the ways on: its choices (the one in force ✅) or a typed answer with an example, its limits and quick values;
 * «⬅️ گام قبل» back to the step before, «⏭ رد شدن» past an optional one (or «⏭ همین بماند» keeping a value it holds),
 * «✖️ انصراف» out. Past the last step, the review card: every field with its value — the panel's «محدودیت‌های بیشتر»
 * (fields not walked) a section of their own —, the panel's refusals marked on their fields, «✏️» for each and one save,
 * «✔️ ساختن»: the panel's own POST. Editing a row starts at its review, from the row as the panel has it now (row()); its
 * save («💾 ذخیره», the panel's PUT) is offered once something changed. A field's choices — the shop's plans, servers —
 * come View::CHOICES_MOST a page, the page each field is on kept in the state. A field of rows (Step::rows(), an offer's
 * gifts) is drawn by the screen itself, each row with a screen of its own that comes back to the step (`at`). A draft an
 * older version left in the chat is read as this one keeps it (upgrade()).
 *
 * Actions, a step named by its key (place(): never by its place, which an update may move): `new`, `edit` (id), `sum`
 * (the review), `ask` (step: asked from the review), `at` (step: asked where the form was — on its way through, or from
 * the review), `prev` (step: the one before it), `skip` (step: left as it is), `clr` (step: emptied), `pick` (step, n,
 * mark: choice n; a switch's 0 on, 1 off), `mt` (step, n, 1|0, mark: choice n ticked or not), `all` (step), `done` (step:
 * the ticks, or the rows, done — none ticked refused where Step::refusesNone() says so, too few rows where refusesRows()
 * does), `undo` (step: the rows as they were when the review asked them), `q` (step, n: quick value n), `pg` (step, n: the
 * choices' page n), `save`; the answer to a typed field is `v` (step). A tick carries the state it sets, a choice a mark
 * of it (Button::about()) — the rows read afresh, a plan added or deleted since never makes it another —, so a second
 * tap lands where the first did.
 *
 * A shell of its own beside the two of described fields (Ui\DescribedScreen): its fields are the bot's own Steps, walked
 * back and forth, with choices read from the shop and paged, several ticked, and rows with screens of their own.
 */
abstract class FormScreen extends BaseScreen
{
    /** The update the form is answering, for a hook that reads what the form keeps beside its draft (back(), path()). */
    protected ?Admin $here = null;

    /** The screen's id, as MarketingScreens registers it. */
    abstract protected function screen(): string;

    /**
     * The title (plain text): «➕ افزودن …» for a new one (`$id` 0), «✏️ ویرایش …» for a row.
     *
     * @param array<string, mixed> $draft
     */
    abstract protected function title(int $id, array $draft): string;

    /**
     * @return list<string> The sections it is in.
     */
    abstract protected function path(): array;

    /**
     * Its fields, in the panel's order, each under a key of its own.
     *
     * @return list<Step>
     */
    abstract protected function steps(Admin $admin): array;

    /**
     * A new one's draft: every field's starting value.
     *
     * @return array<string, mixed>
     */
    abstract protected function blank(Admin $admin): array;

    /**
     * Where «✖️ انصراف» goes for row `$id` (0: a new one): its screen, action and arguments.
     *
     * @return array{0: string, 1: string, 2: list<int|string>}
     */
    abstract protected function back(int $id): array;

    /**
     * The draft as the API takes it.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    abstract protected function body(array $draft): array;

    /**
     * Save: the panel's POST for a new one (`$id` 0), its PUT for row `$id`; the row it answers.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     * @throws ApiRefusal
     */
    abstract protected function store(Admin $admin, int $id, array $body): array;

    /**
     * What is shown once saved (the row's screen), saying so.
     *
     * @param array<string, mixed> $row
     * @throws ApiRefusal
     */
    abstract protected function done(Admin $admin, array $row, bool $created): View;

    /**
     * Row `$id` as the panel has it now — read afresh, never a list's kept page: its PUT sends the whole form back —, to
     * edit; null for none.
     *
     * @return array<string, mixed>|null
     * @throws ApiRefusal
     */
    protected function row(Admin $admin, int $id): ?array
    {
        return null;
    }

    /**
     * A row's draft, to edit it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function draftOf(array $row): array
    {
        return $row;
    }

    /**
     * The heading of the fields not walked on the review (the panel's «محدودیت‌های بیشتر»); '' to keep them on the one
     * card with the rest.
     */
    protected function laterTitle(): string
    {
        return '';
    }

    /**
     * The words of a new one's review: the line over its card, and its save's label.
     *
     * @return array{0: string, 1: string}
     */
    protected function making(): array
    {
        return [Marketing::REVIEW, Words::CREATE];
    }

    /**
     * Notes under the review (HTML): what the panel says beside its form.
     *
     * @param array<string, mixed> $draft
     * @return list<string>
     */
    protected function notes(Admin $admin, int $id, array $draft): array
    {
        return [];
    }

    /**
     * A field of rows (Step::rows()) on its step: what is said of the rows and their buttons, «➕» one too.
     *
     * @param array<string, mixed> $draft
     */
    protected function drawRows(View $view, Admin $admin, Step $step, array $draft): void {}

    /**
     * Why a field of rows cannot be left as the draft has it (too few of them); null when it can.
     *
     * @param array<string, mixed> $draft
     */
    protected function refusesRows(Step $step, array $draft): ?string
    {
        return null;
    }

    /**
     * Open the form on `$draft`: walked through from its first field, or at its review — of row `$id`, or a new one (0)
     * that starts as something. `$kept` stays beside the draft until it is saved or left (where the form was opened from).
     *
     * @param array<string, mixed> $draft
     * @param array<string, mixed> $kept
     */
    protected function begin(Admin $admin, int $id, array $draft, bool $walk, array $kept = []): View
    {
        $this->here = $admin;
        $admin->forget($this->screen());
        $admin->remember($this->screen(), [...$kept, 'id' => $id, 'draft' => $draft, ...($id > 0 ? ['was' => $draft] : []), 'walk' => $walk, 'errors' => []]);

        return $walk ? $this->next($admin, $this->steps($admin), -1) : $this->review($admin, $this->steps($admin));
    }

    public function show(Admin $admin, array $args): View
    {
        $this->here = $admin;
        if (!$this->open($admin)) {
            return $this->leave($admin);
        }
        $admin->remember($this->screen(), ['walk' => false]);

        return $this->review($admin, $this->steps($admin));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $this->here = $admin;
        if ($action === 'new') {
            return $this->begin($admin, 0, $this->blank($admin), true);
        }
        if ($action === 'edit') {
            $id = self::id($args);
            $row = $this->row($admin, $id);
            if ($row === null) {
                return $this->leave($admin);
            }

            // When it was last saved, sent back with its save: refused once anyone has saved it since (OpenedRow).
            return $this->begin($admin, $id, $this->draftOf($row), false, ['opened' => (string) ($row['updated_at'] ?? '')]);
        }
        if (!$this->open($admin)) {
            return $this->leave($admin);
        }

        $steps = $this->steps($admin);
        if ($action === 'save') {
            return $this->save($admin, $steps);
        }
        if ($action === 'sum') {
            $admin->remember($this->screen(), ['walk' => false]);

            return $this->review($admin, $steps);
        }
        $index = self::place($steps, $args);
        $step = $steps[$index] ?? null;
        $draft = $this->draft($admin);
        if ($step === null || !$step->shown($draft)) {
            return $this->review($admin, $steps);
        }

        switch ($action) {
            case 'ask':
                // Rows are changed as they are added, moved and removed, on screens of their own: «✖️ انصراف» puts them back.
                $admin->remember($this->screen(), ['walk' => false, 'rows' => $step->type === Step::ROWS ? [$step->key => $draft[$step->key] ?? null] : null]);

                return $this->ask($admin, $steps, $index);
            case 'undo':
                $rows = Json::part($admin->state($this->screen()), 'rows');
                if ($step->type === Step::ROWS && array_key_exists($step->key, $rows)) {
                    $this->put($admin, $step, $rows[$step->key]);
                }

                return $this->review($admin, $steps);
            case 'at':
                return $this->ask($admin, $steps, $index);
            case 'prev':
                return $this->ask($admin, $steps, $this->walking($admin) ? ($this->previous($steps, $draft, $index) ?? $index) : $index);
            case 'skip':
                return $this->after($admin, $steps, $index);
            case 'clr':
                if (!$step->optional) {
                    break;
                }
                $this->put($admin, $step, null);

                return $this->after($admin, $steps, $index);
            case 'pick':
                if ($step->type === Step::MULTI || $step->type === Step::ROWS) {
                    break;
                }
                $key = $step->type === Step::TOGGLE ? ([1, 0][self::id($args, 1)] ?? null) : $this->option($admin, $step, $args, 2);
                if ($key === null) {
                    // A choice gone since its button was drawn: the step asked again, as it stands.
                    return $step->type === Step::TOGGLE ? $this->review($admin, $steps) : $this->ask($admin, $steps, $index);
                }
                $this->put($admin, $step, $step->type === Step::TOGGLE ? $key === 1 : ($key === '' ? null : $key));

                return $this->after($admin, $steps, $index);
            case 'pg':
                $pages = Json::part($admin->state($this->screen()), 'pages');
                $pages[$step->key] = self::page($args, 1);
                $admin->remember($this->screen(), ['pages' => $pages]);

                return $this->ask($admin, $steps, $index);
            case 'mt':
                if ($step->type !== Step::MULTI) {
                    break;
                }
                $keys = array_keys($step->options());
                $key = $this->option($admin, $step, $args, 3);
                if ($key !== null) {
                    $chosen = is_array($draft[$step->key] ?? null) ? $draft[$step->key] : [];
                    // Ticked (1) or not (0) as the button said — a tap twice is one; an older window's carries neither and
                    // turns it over.
                    $tick = isset($args[2]) ? $args[2] === '1' : !in_array($key, $chosen, true);
                    $chosen = $tick ? [...$chosen, $key] : array_values(array_diff($chosen, [$key]));
                    // In the choices' own order, each once.
                    $this->put($admin, $step, array_values(array_filter($keys, static fn(int|string $one): bool => in_array($one, $chosen, true))));
                }

                return $this->ask($admin, $steps, $index);
            case 'all':
                if ($step->type !== Step::MULTI) {
                    break;
                }
                $this->put($admin, $step, $step->all !== '' ? null : []);

                return $this->ask($admin, $steps, $index);
            case 'done':
                $few = $step->type === Step::ROWS ? $this->refusesRows($step, $draft) : null;
                if ($few !== null) {
                    $admin->alert($few);

                    return $this->ask($admin, $steps, $index);
                }
                $chosen = $draft[$step->key] ?? null;
                if ($step->type === Step::ROWS) {
                    // The rows are the draft's as they stand; what was refused of them before is said no more.
                    $this->put($admin, $step, $chosen);
                } elseif (is_array($chosen) && $step->noneTicked !== '') {
                    // Rows deleted since are let go; none left is refused, never taken for every one — that is «همه»'s own
                    // button.
                    $kept = $step->offered($chosen);
                    if ($kept === []) {
                        $admin->alert($step->noneTicked);

                        return $this->ask($admin, $steps, $index);
                    }
                    if (count($kept) !== count($chosen)) {
                        $this->put($admin, $step, $kept);
                    }
                } elseif (is_array($chosen) && $chosen === []) {
                    if ($step->all === '') {
                        $admin->alert('دست‌کم یکی را انتخاب کنید.');

                        return $this->ask($admin, $steps, $index);
                    }
                    $this->put($admin, $step, null);
                }

                return $this->after($admin, $steps, $index);
            case 'q':
                $quick = $step->quick[self::id($args, 1)] ?? null;
                if ($quick === null) {
                    break;
                }
                $this->put($admin, $step, $quick[1]);

                return $this->after($admin, $steps, $index);
        }

        return $this->review($admin, $steps);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $this->here = $admin;
        if (!$this->open($admin)) {
            return $this->leave($admin);
        }
        $steps = $this->steps($admin);
        $index = self::place($steps, $args);
        $step = $steps[$index] ?? null;
        if ($action !== 'v' || $step === null) {
            return $this->review($admin, $steps);
        }
        $this->put($admin, $step, $step->read($answer));

        return $this->after($admin, $steps, $index);
    }

    /**
     * The place among `$steps` of the one a button's or a question's first argument names: its key — or its place, as one
     * drawn before 0.13.0 has it. -1 for none: data that names none is no first field.
     *
     * @param list<Step> $steps
     * @param list<string> $args
     */
    private static function place(array $steps, array $args): int
    {
        $named = $args[0] ?? '';
        foreach ($steps as $index => $step) {
            if ($step->key === $named) {
                return $index;
            }
        }

        return ctype_digit($named) ? (int) $named : -1;
    }

    /**
     * The draft as it stands (upgrade()).
     *
     * @return array<string, mixed>
     */
    protected function draft(Admin $admin): array
    {
        $draft = $admin->state($this->screen())['draft'] ?? [];

        return is_array($draft) ? $this->upgrade($draft) : [];
    }

    /**
     * A draft an older version left in the chat (a field kept under another key then), as this one keeps it; any draft
     * as it is by default.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    protected function upgrade(array $draft): array
    {
        return $draft;
    }

    /**
     * The review card: every field shown with its value — the panel's refusals marked on theirs and said under the card —,
     * the fields not walked in a section of their own (laterTitle()), the notes, «✏️» for each field (a switch the state
     * a tap sets), and the save — «✔️ ساختن» for a new one, «💾 ذخیره» for a row once something changed — beside
     * «✖️ انصراف»; a row unchanged has the way back instead, one someone else saved meanwhile «🔄 دیدن نسخه تازه» for its
     * save.
     *
     * @param list<Step> $steps
     */
    private function review(Admin $admin, array $steps): View
    {
        $state = $admin->state($this->screen());
        $id = (int) ($state['id'] ?? 0);
        $draft = $this->draft($admin);
        $errors = Json::part($state, 'errors');
        $view = View::make($this->title($id, $draft), ...$this->path());
        if ($id === 0) {
            $view->line($this->making()[0]);
        }

        $parted = $this->laterTitle() !== '';
        $facts = [];
        $later = [];
        $refused = [];
        $fields = [];
        $buttons = [];
        foreach ($steps as $step) {
            if (!$step->shown($draft)) {
                continue;
            }
            $fields = [...$fields, ...$step->fields()];
            $value = $draft[$step->key] ?? null;
            // The refusals under any field it is sent as (a code's plans and categories).
            $said = array_values(array_filter(array_map(static fn(string $field): mixed => $errors[$field] ?? null, $step->fields()), is_string(...)));
            $label = ($said !== [] ? '⚠️ ' : '') . $step->label;
            if ($parted && !$step->walked) {
                $later[$label] = $step->display($value);
            } else {
                $facts[$label] = $step->display($value);
            }
            foreach ($said as $error) {
                $refused[] = Fmt::refused($step->label, $error);
            }
            $buttons[] = $this->button($step, $value);
        }
        foreach ($errors as $field => $message) {
            if (!in_array($field, $fields, true) && is_string($message)) {
                $refused[] = '⚠️ ' . Fmt::e($message);
            }
        }
        $view->card($facts)->lines(...$refused);
        if ($later !== []) {
            $view->section($this->laterTitle())->card($later);
        }
        foreach ($this->notes($admin, $id, $draft) as $note) {
            $view->note($note);
        }
        $changed = $id > 0 && self::changed($this->upgrade(Json::part($state, 'was')), $draft);
        if ($id > 0) {
            $view->line()->line($changed ? '<b>' . Words::UNSAVED . '</b>' : '<i>' . Fmt::e(Marketing::UNCHANGED) . '</i>');
        }
        $view->tiles(...$buttons);
        [$screen, $action, $args] = $this->back($id);
        if ($id > 0 && !$changed) {
            return $view->back($screen, $action, ...$args);
        }
        if (isset($errors['updated_at'], $state['opened'])) {
            // Someone else saved it since: this draft is never saved over theirs.
            return $view->row(Button::to(Words::SEE_FRESH, $this->screen(), 'edit', $id), Button::to(Words::CANCEL, $screen, $action, ...$args));
        }

        return $view->row(Button::to($id === 0 ? $this->making()[1] : Words::SAVE, $this->screen(), 'save')->success(), Button::to(Words::CANCEL, $screen, $action, ...$args));
    }

    /**
     * Whether a field of the draft is no more as it `$was`: an empty text and none are one, but 0 is not none, nor is the
     * code «0100» the code «100».
     *
     * @param array<string, mixed> $was
     * @param array<string, mixed> $draft
     */
    private static function changed(array $was, array $draft): bool
    {
        foreach (array_keys($was + $draft) as $key) {
            $before = $was[$key] ?? null;
            $now = $draft[$key] ?? null;
            $same = is_array($before) && is_array($now) ? $before == $now : $before === $now || (Step::blank($before) && Step::blank($now));
            if (!$same) {
                return true;
            }
        }

        return false;
    }

    /**
     * A field's button on the review, saying only what it does: a switch the state a tap sets (pick 0: on, 1: off —
     * never "the opposite of now": a tap twice is one), any other «✏️ {label}».
     */
    private function button(Step $step, mixed $value): Button
    {
        if ($step->type !== Step::TOGGLE) {
            return Button::to(Words::edit($step->label), $this->screen(), 'ask', $step->key);
        }
        $on = (bool) $value;
        $label = $step->active ? ($on ? Words::DEACTIVATE : Words::ACTIVATE) : Words::turn(!$on, $step->label);

        return Button::to($label, $this->screen(), 'pick', $step->key, $on ? 1 : 0);
    }

    /**
     * Ask field `$index`: its question, where the walk is, its hint and value now, then its choices as buttons or a typed
     * answer — with the ways back, on and out.
     *
     * @param list<Step> $steps
     */
    private function ask(Admin $admin, array $steps, int $index): View
    {
        $step = $steps[$index];
        $state = $admin->state($this->screen());
        $walk = $this->walking($admin);
        $id = (int) ($state['id'] ?? 0);
        $draft = $this->draft($admin);
        $value = $draft[$step->key] ?? null;
        $trail = [...$this->path(), Fmt::bare($this->title($id, $draft))];

        $head = [];
        if ($walk) {
            $head[] = $this->progress($steps, $draft, $index);
        }
        if ($step->hint !== '') {
            $head[] = Fmt::e($step->hint);
        }
        [$screen, $action, $args] = $this->back($id);
        $cancel = match (true) {
            $walk => Button::to(Words::CANCEL, $screen, $action, ...$args),
            $step->type === Step::ROWS => Button::to(Words::CANCEL, $this->screen(), 'undo', $step->key),
            default => Button::to(Words::CANCEL, $this->screen(), 'sum'),
        };
        $previous = $walk && $this->previous($steps, $draft, $index) !== null ? Button::to(Words::PREVIOUS_STEP, $this->screen(), 'prev', $step->key) : null;

        if ($step->tapped()) {
            $view = View::make('✍️ ' . $step->question, ...$trail)->transient()->lines(...$head);
            if ($step->type === Step::ROWS) {
                $this->drawRows($view, $admin, $step, $draft);

                return $view->row(Button::to(Marketing::TICKED, $this->screen(), 'done', $step->key)->success())->row($previous)->row($cancel);
            }
            $chips = [];
            // The page first shown: the one the field was left on, else the one with its choice.
            $at = 0;
            if ($step->type === Step::TOGGLE) {
                $words = $step->active ? ['فعال', 'غیرفعال'] : ['بله', 'خیر'];
                $chips = [
                    Button::to(((bool) $value ? Words::PICKED : '') . $words[0], $this->screen(), 'pick', $step->key, 0),
                    Button::to((!(bool) $value ? Words::PICKED : '') . $words[1], $this->screen(), 'pick', $step->key, 1),
                ];
            } elseif ($step->type === Step::CHOICE) {
                foreach (array_keys($step->options()) as $n => $key) {
                    $chosen = $value === null ? $key === '' : (string) $key === (string) (is_scalar($value) ? $value : '');
                    $at = $chosen ? $n : $at;
                    $chips[] = Button::to(($chosen ? Words::PICKED : '') . $step->options()[$key], $this->screen(), 'pick', $step->key, $n)->about($key);
                }
            } else {
                $chosen = is_array($value) ? $value : null;
                if ($step->all !== '') {
                    $view->row(Button::to(($chosen === null ? Words::PICKED : '') . $step->all, $this->screen(), 'all', $step->key));
                }
                foreach (array_keys($step->options()) as $n => $key) {
                    $ticked = $chosen !== null && in_array($key, $chosen, true);
                    $chips[] = Button::to(Words::tick($ticked) . $step->options()[$key], $this->screen(), 'mt', $step->key, $n, $ticked ? 0 : 1)->about($key);
                }
            }
            if ($chips === []) {
                $view->line('<i>چیزی برای انتخاب نیست.</i>');
            }
            $pages = Json::part($state, 'pages');
            $page = is_int($pages[$step->key] ?? null) ? $pages[$step->key] : intdiv($at, View::CHOICES_MOST) + 1;
            $view->paged(count($chips) > 4 ? 2 : 1, $chips, $page, fn(int $to): array => [$this->screen(), 'pg', [$step->key, $to]]);
            if ($step->type === Step::MULTI) {
                $view->row(Button::to(Marketing::TICKED, $this->screen(), 'done', $step->key)->success());
            }

            return $view->row($previous)->row($cancel);
        }

        $prompt = new Prompt($step->question, $this->screen(), 'v', [$step->key], implode("\n", $head), $cancel);
        if (!Step::blank($value)) {
            $prompt->current($step->typed($value));
        } elseif (!$walk) {
            // Nothing there: what that means («بدون سقف»), no value to copy.
            $prompt->current($step->none, copyable: $step->none === Fmt::NONE);
        }
        $prompt->example($step->exampleOf())->limits($step->limits());
        $quick = [];
        foreach ($step->quick as $n => [$label]) {
            $quick[] = Button::to($label, $this->screen(), 'q', $step->key, $n);
        }
        if ($step->optional && !Step::blank($value)) {
            $prompt->clearable($this->screen(), 'clr', $step->key);
        }
        $onward = $walk && ($step->optional || !Step::blank($value)) ? Button::to(Step::blank($value) ? Words::SKIP : Marketing::KEEP, $this->screen(), 'skip', $step->key) : null;
        // A question asked from inside the form says so, whatever window came before it.
        $admin->here($trail);

        return $admin->ask($prompt->choices(...$quick)->ways($previous, $onward));
    }

    /**
     * The choice of `$step` a button names: the one at its place (`$args[1]`) while it is still the one the button is
     * about (`$args[$at]`, Button::isAbout()), else that one wherever it is now — the step's rows read afresh, a plan added
     * or deleted since the button was drawn —; null, said so, once it is gone. A button of an older version, with no mark:
     * its place.
     *
     * @param list<string> $args
     */
    private function option(Admin $admin, Step $step, array $args, int $at): int|string|null
    {
        $keys = array_keys($step->options());
        $key = $keys[self::id($args, 1)] ?? null;
        if (!isset($args[$at]) || ($key !== null && Button::isAbout($args, $key))) {
            return $key;
        }
        foreach ($keys as $one) {
            if (Button::isAbout($args, $one)) {
                return $one;
            }
        }
        $admin->alert('این گزینه دیگر در فهرست نیست؛ دوباره انتخاب کنید.');

        return null;
    }

    /**
     * Where the walk is at step `$index`, as its first line: «گام ۲ از ۶» and a bar.
     *
     * @param list<Step> $steps
     * @param array<string, mixed> $draft
     */
    private function progress(array $steps, array $draft, int $index): string
    {
        $walked = $this->walked($steps, $draft);
        $place = array_search($index, $walked, true);
        $at = ($place === false ? 0 : $place) + 1;

        return Fmt::e(Words::step($at, count($walked))) . '  ' . str_repeat('▰', $at) . str_repeat('▱', max(0, count($walked) - $at));
    }

    /**
     * The places of the steps asked on the way through, as the draft stands.
     *
     * @param list<Step> $steps
     * @param array<string, mixed> $draft
     * @return list<int>
     */
    private function walked(array $steps, array $draft): array
    {
        return array_keys(array_filter($steps, static fn(Step $step): bool => $step->walked && $step->shown($draft)));
    }

    /**
     * The step asked on the way through before step `$index`; null for the first.
     *
     * @param list<Step> $steps
     * @param array<string, mixed> $draft
     */
    private function previous(array $steps, array $draft, int $index): ?int
    {
        $before = array_filter($this->walked($steps, $draft), static fn(int $at): bool => $at < $index);

        return $before === [] ? null : max($before);
    }

    /** Whether the form is being walked through (a new one, before its review). */
    private function walking(Admin $admin): bool
    {
        return (bool) ($admin->state($this->screen())['walk'] ?? false);
    }

    /**
     * After field `$index` is set: the next field on the way through, else the review.
     *
     * @param list<Step> $steps
     */
    private function after(Admin $admin, array $steps, int $index): View
    {
        return $this->walking($admin) ? $this->next($admin, $steps, $index) : $this->review($admin, $steps);
    }

    /**
     * The first field after `$index` asked on the way through, shown as the draft stands; the review past the last.
     *
     * @param list<Step> $steps
     */
    private function next(Admin $admin, array $steps, int $index): View
    {
        foreach ($this->walked($steps, $this->draft($admin)) as $at) {
            if ($at > $index) {
                return $this->ask($admin, $steps, $at);
            }
        }
        $admin->remember($this->screen(), ['walk' => false]);

        return $this->review($admin, $steps);
    }

    /**
     * Save the draft: the row's screen, or the review with the panel's refusals marked on their fields.
     *
     * @param list<Step> $steps
     * @throws ApiRefusal anything but a form refused
     */
    private function save(Admin $admin, array $steps): View
    {
        $state = $admin->state($this->screen());
        $id = (int) ($state['id'] ?? 0);
        try {
            $row = $this->store($admin, $id, $this->body($this->draft($admin)) + (isset($state['opened']) ? ['updated_at' => $state['opened']] : []));
        } catch (ApiRefusal $refusal) {
            if ($refusal->status !== 422 || $refusal->errors === []) {
                throw $refusal;
            }
            $errors = [];
            foreach ($refusal->errors as $field => $messages) {
                if ($messages !== []) {
                    $errors[$field] = $messages[0];
                }
            }
            // A field several steps share (a code's `value`: its percent or its amount) is labelled by the one shown.
            $draft = $this->draft($admin);
            $labels = [];
            foreach ($steps as $step) {
                foreach ($step->shown($draft) ? $step->fields() : [] as $field) {
                    $labels[$field] ??= $step->label;
                }
            }
            $admin->remember($this->screen(), ['errors' => $errors, 'walk' => false]);
            $admin->alert($refusal->lines($labels));

            return $this->review($admin, $steps);
        }
        // Ended the moment the panel answers, before anything that can fail after it (a file Telegram refuses, the next
        // screen's read): the chat's turn saves this whatever comes next, and a second tap finds no draft to save again.
        $admin->forget($this->screen());

        return $this->done($admin, $row, $id === 0);
    }

    /** Set a field in the draft, its refusals gone — under every field it is sent as. */
    private function put(Admin $admin, Step $step, mixed $value): void
    {
        $state = $admin->state($this->screen());
        $draft = $this->draft($admin);
        $draft[$step->key] = $value;
        $errors = array_diff_key(Json::part($state, 'errors'), array_flip($step->fields()));
        $admin->remember($this->screen(), ['draft' => $draft, 'errors' => $errors]);
    }

    /** Whether a draft is open (a button of a form saved or left since is not). */
    private function open(Admin $admin): bool
    {
        return is_array($admin->state($this->screen())['draft'] ?? null);
    }

    /** For a form no longer open (or a row gone): where a new one's «✖️ انصراف» goes, the list. */
    private function leave(Admin $admin): View
    {
        [$screen, $action, $args] = $this->back(0);

        return $admin->open($screen, $action, $args);
    }
}
