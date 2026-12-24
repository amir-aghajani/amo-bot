<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Servers;

use App\Modules\Providers\Enums\Delivery;
use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\DescribedForm;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\FormScreen;
use App\Modules\Telegram\Admin\Sections\Owner\Words;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words as UiWords;

/**
 * A server's form on its connector (the panel's ServerForm), drawn from the connector's description (GET
 * /servers/drivers): a new server walks its basic fields, then its card; an existing one's «تنظیمات اتصال» open on the
 * card, secrets kept unless typed again or cleared. «🧪 تست اتصال» asks the panel with the draft before anything is
 * saved — a saved server's test sends its id, so its kept secrets stand in —; a new server is asked as it is added, and
 * its page shows what its panel answered. A connector whose form has a part only the web panel draws («پنل سفارشی»'s
 * recipe) is added there; its servers' other settings edit here, that part kept as it is (DescribedForm) — with its
 * pass of a test run, or its owner's choice to sell without one, while what they were of stays. «تحویل سرویس»
 * offers the username and password only where the panel gives them (deliveries()) — the one kept stays offered, for the
 * API to say why it no longer goes.
 *
 * Actions besides the form's: `new` (driver key), `edit` (server id), `test`.
 */
final class ServerFormScreen extends FormScreen
{
    public const ID = 'svf';

    /** A server whose form has a part only the web panel draws («پنل سفارشی»'s recipe), added from the bot. */
    public const ADD_ON_WEB = 'دستورهای این پنل (نحوه ورود، درخواست هر کار و جای مقدارها در جواب‌ها) در پنل وب تعریف و آزموده می‌شوند؛ این سرور را از پنل وب، بخش سرورها اضافه کنید. بعد از آن، بقیه تنظیماتش را اینجا هم می‌توانید ویرایش کنید.';

    /** The card of such a server's connection: what is edited where. */
    public const WEB_ONLY = 'دستورهای این پنل فقط در پنل وب ویرایش می‌شوند؛ بقیه تنظیمات اینجا. بعد از تغییر آدرس پنل یا تحویل سرویس، در پنل وب آزمایش کامل را دوباره اجرا کنید یا «بدون آزمایش کامل بفروش» را بزنید و ذخیره کنید تا سرور دوباره فروخته شود.';

    public function allows(AdminSeat $seat): bool
    {
        return $seat->isOwner();
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function form(Admin $admin, array $state): ?DescribedForm
    {
        $driver = ServerWords::driver($admin, (string) ($state['driver'] ?? ''));

        return $driver === null ? null : new DescribedForm(self::deliveries(Json::rows($driver, 'fields'), $state), $this->crypt);
    }

    /**
     * `$fields` with «تحویل سرویس» offering the username and password (Delivery::credentials()) only where the panel
     * gives them — the server's own capabilities (`credentials` in the state: a custom panel's are its recipe's), a new
     * one's connector's — or where the server keeps one of them now.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    private static function deliveries(array $fields, array $state): array
    {
        if (($state['credentials'] ?? false) === true) {
            return $fields;
        }
        $kept = Json::text(Json::part($state, 'stored'), 'delivery');

        return array_map(static fn(array $field): array => ($field['name'] ?? null) !== 'delivery' ? $field : ['options' => array_values(array_filter(
            is_array($field['options'] ?? null) ? $field['options'] : [],
            static fn(mixed $option): bool => is_array($option) && (!Delivery::of($option['value'] ?? null)->credentials() || ($option['value'] ?? null) === $kept),
        ))] + $field, $fields);
    }

    protected function title(array $state): string
    {
        return self::isNew($state) ? UiWords::add('سرور') . ' ' . (string) ($state['label'] ?? '') : UiWords::edit('تنظیمات اتصال');
    }

    protected function path(array $state): array
    {
        $path = [UiWords::ROOT, Fmt::bare(ServersScreen::TITLE)];

        return self::isNew($state) ? $path : [...$path, Fmt::name((string) ($state['name'] ?? ''))];
    }

    protected function saveLabel(array $state): string
    {
        return self::isNew($state) ? '✔️ افزودن سرور' : UiWords::SAVE;
    }

    protected function leave(Admin $admin, array $state): View
    {
        return self::isNew($state) ? $admin->open(ServerDriversScreen::ID) : $admin->open(ServerScreen::ID, 'show', [(int) ($state['key'] ?? 0)]);
    }

    protected function intro(View $view, Admin $admin, array $state): void
    {
        if (!self::isNew($state)) {
            $driver = ServerWords::driver($admin, (string) ($state['driver'] ?? ''));
            if ($driver !== null && DescribedForm::webOnly(Json::rows($driver, 'fields'))) {
                $view->line('<i>' . self::WEB_ONLY . '</i>');
            }

            return;
        }
        $view->line('<i>اطلاعات اتصال به پنل را وارد کنید؛ قبل از ذخیره می‌توانید اتصال را تست کنید.</i>');
    }

    protected function folded(array $state): string
    {
        return implode("\n", array_map(static fn(mixed $note): string => 'ℹ️ ' . Words::note(is_scalar($note) ? (string) $note : ''), (array) ($state['notes'] ?? [])));
    }

    protected function extra(View $view, Admin $admin, array $state): void
    {
        if (is_array($state['probe'] ?? null)) {
            // Read with the draft's «تحویل سرویس», as the panel's form reads it: a server delivering configs needs no links.
            // Whether the draft's panel gives configs is the probe's own word on it (its capabilities).
            $delivery = Delivery::of(self::draftOf($state)['delivery'] ?? null);
            $view->section('🧪 نتیجه تست اتصال')->lines(...ServerWords::probe($state['probe'], ServerWords::driver($admin, (string) ($state['driver'] ?? '')), $delivery));
        }
        $view->row(Button::to('🧪 تست اتصال', self::ID, 'test'));
    }

    protected function action(Admin $admin, string $action, array $args, array $state, DescribedForm $form): View
    {
        switch ($action) {
            case 'new':
                $driver = ServerWords::driver($admin, $args[0] ?? '');
                if ($driver === null) {
                    return $admin->open(ServerDriversScreen::ID);
                }
                if (DescribedForm::webOnly(Json::rows($driver, 'fields'))) {
                    return View::make(UiWords::add('سرور') . ' ' . (string) ($driver['label'] ?? ''), UiWords::ROOT, Fmt::bare(ServersScreen::TITLE))
                        ->line(self::ADD_ON_WEB)
                        ->back(ServerDriversScreen::ID);
                }

                $state = [
                    'key' => 0,
                    'driver' => $driver['key'],
                    'label' => (string) ($driver['label'] ?? ''),
                    'notes' => array_values(array_filter((array) ($driver['notes'] ?? []), is_string(...))),
                    'stored' => null,
                    'credentials' => Json::on(Json::part($driver, 'traits'), 'credentials'),
                ];

                return $this->begin($admin, $state, $this->form($admin, $state) ?? $form, walk: true);
            case 'edit':
                $id = self::id($args);
                $server = (array) ($admin->api->get("/servers/{$id}")['server'] ?? []);
                $state = [
                    'key' => $id,
                    'driver' => (string) ($server['driver'] ?? ''),
                    'name' => (string) ($server['name'] ?? ''),
                    'stored' => Json::part($server, 'form'),
                    'opened' => (string) ($server['updated_at'] ?? ''),
                    'credentials' => ServerWords::givesCredentials($server),
                ];
                $edited = $this->form($admin, $state);
                if ($edited === null) {
                    $admin->alert(ServerWords::NO_FORM);

                    return $admin->open(ServerScreen::ID, 'show', [$id]);
                }

                return $this->begin($admin, $state, $edited, walk: false);
            case 'test':
                if (!isset($state['draft'])) {
                    break;
                }
                $body = $form->payload(self::draftOf($state)) + ['driver' => (string) $state['driver']] + (self::isNew($state) ? [] : ['id' => (int) $state['key']]);
                try {
                    $probe = (array) ($admin->api->post('/servers/test', $body)['probe'] ?? []);
                } catch (ApiRefusal $refusal) {
                    return $this->refused($admin, $state, $form, $refusal);
                }
                $state['probe'] = $probe;
                $admin->remember(self::ID, ['probe' => $probe]);
                $admin->notice(Json::on($probe, 'ok') ? '✅ اتصال برقرار شد' : '❌ اتصال برقرار نشد');

                return $this->card($admin, $state, $form);
        }

        return parent::action($admin, $action, $args, $state, $form);
    }

    protected function save(Admin $admin, array $state, DescribedForm $form): View
    {
        $body = $form->payload(self::draftOf($state)) + ['driver' => (string) $state['driver']];
        if (self::isNew($state)) {
            $answer = $admin->api->post('/servers', $body);
            $id = (int) ($answer['server']['id'] ?? 0);
            $admin->forget(self::ID);
            // The new server's page shows what its panel answered as it was added.
            $admin->remember(ServerScreen::ID, ['id' => $id, 'probe' => Json::object($answer, 'probe')]);
            $admin->notice('✅ سرور اضافه شد');

            return $admin->open(ServerScreen::ID, 'show', [$id]);
        }
        $id = (int) $state['key'];
        $admin->api->put("/servers/{$id}", $body + self::opened($state));
        $admin->forget(self::ID);
        // A check made with the settings before says nothing of the ones now.
        $admin->remember(ServerScreen::ID, ['id' => $id, 'probe' => null]);
        $admin->notice('✅ تنظیمات سرور ذخیره شد');

        return $admin->open(ServerScreen::ID, 'show', [$id]);
    }
}
