<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Keyboard;

use App\Core\Exceptions\SettingsChangedException;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\OpenedSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Texts\PremiumText;
use App\Support\Input;
use App\Support\Text;
use Psr\Log\LoggerInterface;

/**
 * The admin's keyboard layouts (settings `bot.keyboard.<name>`), each with a built-in default; only the start menu
 * exists today. A stored layout is read back through the same checks as a save: one that fails them shows the built-in
 * menu instead, so a bad row never takes the menu away. A button whose action this shop lacks is refused on save and
 * dropped on read.
 */
final class KeyboardLayouts
{
    public const START = 'start';

    /** name => admin-facing title */
    public const NAMES = [self::START => 'منوی شروع'];

    public const MAX_ROWS = 12;
    /** Telegram caps an inline row at 8 buttons; the same keeps reply keyboards readable. */
    public const MAX_PER_ROW = 8;
    public const LABEL_MAX = 64;

    /**
     * A line break in a label, with the spaces around it: the panel's button dialog's LINE_BREAK, each side adding what
     * the other's \s lacks — JavaScript's has U+FEFF, PHP's U+0085.
     */
    private const LINE_BREAK = '/(?:[^\S\r\n]|\x{FEFF})*[\r\n]+(?:[^\S\r\n]|\x{FEFF})*/u';

    /** A premium emoji's tag, or what is left of one, in a label. */
    private const PREMIUM_TAG = '~</?tg-emoji~i';

    private const PREMIUM_IN_LABEL = 'ایموجی پرمیوم در متن دکمه به صورت کد دیده می‌شود؛ آن را به عنوان آیکون دکمه انتخاب کنید.';

    public function __construct(
        private readonly Settings $settings,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::NAMES);
    }

    /** The keyboard as the admin laid it out — the built-in one when they never did, or what is stored fails the checks. */
    public function get(string $name): KeyboardLayout
    {
        $default = self::defaultFor($name);
        $stored = $this->settings->get(self::key($name));
        if ($stored === null) {
            return $default;
        }

        try {
            $layout = self::validate(is_array($stored) ? $stored : [], saving: false);
        } catch (ValidationException) {
            $this->logger->warning('The stored "{name}" keyboard is not a layout the editor would save; the built-in one is shown', ['name' => $name]);

            return $default;
        }

        // Nothing left of it in this shop: the built-in menu, never an empty one.
        return $layout->rows === [] ? $default : $layout;
    }

    /** Whether the admin never saved a layout of their own. */
    public function isDefault(string $name): bool
    {
        return $this->settings->get(self::key($name)) === null;
    }

    /**
     * Validate the editor's layout (Persian messages) and store it.
     *
     * @param array<string, mixed> $input {type, rows: [[{action, label, style, icon}]]}
     * @throws ValidationException|SettingsChangedException
     */
    public function save(string $name, array $input): KeyboardLayout
    {
        self::defaultFor($name); // unknown names throw here
        $layout = self::validate($input, saving: true);
        $this->settings->inTurn(function () use ($name, $input, $layout): void {
            OpenedSettings::ask($input, $this->get($name)->toArray(), self::reading(...));
            $this->settings->set(self::key($name), $layout->toArray());
        });

        return $layout;
    }

    /**
     * The layout a form sends, as it would be kept; one that would be refused, as it was sent.
     *
     * @param array<string, mixed> $sent
     * @return array<string, mixed>
     */
    private static function reading(array $sent): array
    {
        try {
            return self::validate($sent, saving: true)->toArray();
        } catch (ValidationException) {
            return $sent;
        }
    }

    /** Back to the built-in layout. */
    public function reset(string $name): KeyboardLayout
    {
        $this->settings->forget(self::key($name));

        return self::defaultFor($name);
    }

    /** @return array<string, mixed> What the editor loads. */
    public function present(string $name): array
    {
        return [
            'name' => $name,
            'title' => self::NAMES[$name] ?? $name,
            'is_default' => $this->isDefault($name),
        ] + $this->get($name)->toArray();
    }

    /**
     * @param array<string, mixed> $input
     * @param bool $saving The editor's layout, of the current shop's actions alone — not one kept, which may carry an
     *                     action its shop does not have (read without it, and without a row it leaves empty: get() shows
     *                     the built-in menu for one left with nothing)
     * @throws ValidationException
     */
    private static function validate(array $input, bool $saving): KeyboardLayout
    {
        $errors = [];

        $type = is_string($input['type'] ?? null) ? $input['type'] : '';
        if (!in_array($type, KeyboardLayout::TYPES, true)) {
            $errors['type'][] = 'نوع کیبورد باید «پایین صفحه» یا «شیشه‌ای» باشد.';
        }

        $rawRows = is_array($input['rows'] ?? null) ? array_values($input['rows']) : [];
        $rows = [];
        $seenActions = [];
        $seenLabels = [];
        foreach ($rawRows as $r => $rawRow) {
            $rawRow = is_array($rawRow) ? array_values($rawRow) : [];
            if ($rawRow === []) {
                continue; // an emptied row simply disappears
            }
            if (count($rawRow) > self::MAX_PER_ROW) {
                $errors["rows.{$r}"][] = 'هر ردیف حداکثر ' . self::MAX_PER_ROW . ' دکمه می‌گیرد.';
            }

            $row = [];
            foreach ($rawRow as $b => $rawButton) {
                $field = "rows.{$r}.{$b}";
                $rawButton = is_array($rawButton) ? $rawButton : [];
                $action = is_string($rawButton['action'] ?? null) ? $rawButton['action'] : '';
                $label = self::oneLine(Input::text($rawButton, 'label'));
                $style = $rawButton['style'] ?? null;
                $rawIcon = Input::text($rawButton, 'icon');
                $icon = PremiumText::isId($rawIcon) ? $rawIcon : null;

                if (!MainMenu::hasAction($action) || in_array($action, MainMenu::absent(), true)) {
                    if (!$saving) {
                        continue;
                    }
                    $errors[$field][] = 'این دکمه در ربات وجود ندارد.';
                } elseif (isset($seenActions[$action])) {
                    $errors[$field][] = 'دکمه «' . MainMenu::ACTIONS[$action]['title'] . '» دو بار در کیبورد آمده است.';
                }
                $seenActions[$action] = true;

                if (Text::blank($label)) {
                    $errors[$field][] = 'متن دکمه خالی است.';
                } elseif (preg_match(self::PREMIUM_TAG, $label) === 1) {
                    // A label is plain text to Telegram: the tag (pasted from /emoji's template) would be on the button as it is.
                    $errors[$field][] = self::PREMIUM_IN_LABEL;
                } elseif (mb_strlen($label) > self::LABEL_MAX) {
                    $errors[$field][] = 'متن دکمه حداکثر ' . self::LABEL_MAX . ' کاراکتر است.';
                } elseif (isset($seenLabels[$label])) {
                    $errors[$field][] = 'دو دکمه نمی‌توانند یک متن داشته باشند؛ ربات از روی متن می‌فهمد کدام دکمه زده شده.';
                }
                $seenLabels[$label] = true;

                if ($style !== null && $style !== '' && !in_array($style, KeyboardLayout::STYLES, true)) {
                    $errors[$field][] = 'رنگ دکمه باید پیش‌فرض، اصلی، موفقیت یا خطر باشد.';
                }
                if ($icon === null && $rawIcon !== '') {
                    $errors[$field][] = 'آیکون دکمه باید شناسه یک ایموجی پرمیوم باشد.';
                }

                $row[] = ['action' => $action, 'label' => $label, 'style' => in_array($style, KeyboardLayout::STYLES, true) ? $style : null, 'icon' => $icon];
            }
            if ($row !== []) {
                $rows[] = $row;
            }
        }

        if ($rows === [] && $saving) {
            $errors['rows'][] = 'کیبورد دست‌کم یک دکمه لازم دارد.';
        } elseif (count($rows) > self::MAX_ROWS) {
            $errors['rows'][] = 'کیبورد حداکثر ' . self::MAX_ROWS . ' ردیف می‌گیرد.';
        }

        ValidationException::ifAny($errors);

        return new KeyboardLayout($type, $rows);
    }

    /**
     * A label on one line — a button's text is one line, and the bot tells a tap by it —, as the panel's button dialog
     * saves it: each line break with the spaces around it one space, then trimmed (JavaScript's whitespace, as the
     * dialog's trim()); any other control character a space too. So the editor's duplicate check and this one agree.
     */
    private static function oneLine(string $label): string
    {
        $label = (string) preg_replace(self::LINE_BREAK, ' ', $label);
        $label = (string) preg_replace('/\p{Cc}/u', ' ', $label);

        return (string) preg_replace('/^[\s\x{FEFF}]+|[\s\x{FEFF}]+\z/u', '', $label);
    }

    private static function defaultFor(string $name): KeyboardLayout
    {
        return match ($name) {
            self::START => MainMenu::defaultLayout(),
            default => throw new \InvalidArgumentException("Unknown keyboard \"{$name}\"."),
        };
    }

    private static function key(string $name): string
    {
        return "bot.keyboard.{$name}";
    }
}
