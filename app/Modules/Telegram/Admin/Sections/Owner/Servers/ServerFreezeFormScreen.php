<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Servers;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\DescribedForm;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\FormScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * A server's services frozen (the panel's «توقف سرویس‌ها» dialog): what it does and to how many, the reason customers
 * read and whether they are told, then one POST /servers/{id}/freeze and a first batch of its work — or, on a server
 * frozen already, those two changed (PATCH).
 *
 * Actions besides the form's: `new` and `edit` (server id).
 */
final class ServerFreezeFormScreen extends FormScreen
{
    public const ID = 'svcf';

    public function allows(AdminSeat $seat): bool
    {
        return $seat->isOwner();
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function form(Admin $admin, array $state): DescribedForm
    {
        return new DescribedForm([
            DescribedForm::field('reason', 'textarea', 'دلیل', 'مشتری آن را در خبر توقف و در صفحه سرویسش می‌بیند.', placeholder: 'اختلال موقت سرور'),
            DescribedForm::field('notify', 'toggle', 'خبر به مشتری‌ها', 'هر مشتری در تلگرام یا با ایمیل خبردار می‌شود که سرویسش متوقف شده و زمان و حجمش محفوظ است؛ راه افتادن دوباره را هم می‌فهمد.' . (self::isNew($state) ? '' : ' به کسی که خبر گرفته، دوباره پیام نمی‌رود.'), default: true),
        ], $this->crypt);
    }

    protected function title(array $state): string
    {
        return self::isNew($state) ? '❄️ توقف سرویس‌ها' : Words::edit('دلیل و خبر به مشتری‌ها');
    }

    protected function path(array $state): array
    {
        return [Words::ROOT, Fmt::bare(ServersScreen::TITLE), Fmt::name((string) ($state['name'] ?? '')), Fmt::bare(ServerStatesScreen::TITLE)];
    }

    protected function saveLabel(array $state): string
    {
        return self::isNew($state) ? '❄️ متوقف شوند' : Words::SAVE;
    }

    protected function leave(Admin $admin, array $state): View
    {
        return $admin->open(ServerStatesScreen::ID, 'show', [(int) ($state['server'] ?? 0)]);
    }

    protected function intro(View $view, Admin $admin, array $state): void
    {
        if (!self::isNew($state)) {
            return;
        }
        $services = (int) ($state['services'] ?? 0);
        $view->line(($services > 0 ? 'زمان و حجم ' . Fmt::number($services) . ' سرویس فعال' : 'زمان و حجم سرویس‌های فعال') . ' روی «' . Fmt::e(Fmt::name((string) ($state['name'] ?? ''))) . '» در همه فروشگاه‌ها همین حالا می‌ایستد و سرویس‌ها روی پنل خاموش می‌شوند.')
            ->line('تا راه افتادن دوباره، خرید و تمدید هم روی این سرور بسته است.')
            ->line();
    }

    protected function action(Admin $admin, string $action, array $args, array $state, DescribedForm $form): View
    {
        if ($action !== 'new' && $action !== 'edit') {
            return parent::action($admin, $action, $args, $state, $form);
        }
        $id = self::id($args);
        $server = (array) ($admin->api->get("/servers/{$id}")['server'] ?? []);
        $freeze = (array) ($admin->api->get("/servers/{$id}/freeze")['freeze'] ?? []);
        $frozen = Json::text($freeze, 'frozen_at') !== null;
        if ($frozen !== ($action === 'edit')) {
            // An older window's button: frozen, or let run again, since.
            return $admin->open(ServerStatesScreen::ID, 'show', [$id]);
        }
        $state = [
            'key' => $frozen ? $id : 0, 'server' => $id, 'name' => (string) ($server['name'] ?? ''), 'services' => (int) (Json::part($server, 'counts')['active_subscriptions'] ?? 0),
            'stored' => $frozen ? ['reason' => Json::text($freeze, 'reason') ?? '', 'notify' => Json::on($freeze, 'notify')] : null,
        ];

        // Nothing has to be written: what it does is read first, on the form itself.
        return $this->begin($admin, $state, $this->form($admin, $state), walk: false);
    }

    protected function save(Admin $admin, array $state, DescribedForm $form): View
    {
        $id = (int) ($state['server'] ?? 0);
        $body = $form->payload(self::draftOf($state));
        if (self::isNew($state)) {
            $admin->api->post("/servers/{$id}/freeze", $body);
            $admin->api->post("/servers/{$id}/freeze/run");
            $admin->notice('❄️ سرویس‌های این سرور متوقف شدند');
        } else {
            $admin->api->patch("/servers/{$id}/freeze", $body);
            $admin->notice('✅ ذخیره شد');
        }
        $admin->forget(self::ID);

        return $admin->open(ServerStatesScreen::ID, 'show', [$id]);
    }
}
