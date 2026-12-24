<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Database\ChangeFeed;
use App\Core\Http\ApiController;
use App\Modules\Auth\Principal;
use App\Modules\Settings\Services\ConfigSettings;
use App\Support\Input;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The installation's configuration (config.php) on the owner's settings screen: its groups, the checks offered before a
 * save and after it (a test email, a test SMS, the SMS account's credit), and the cron trigger's full address for the
 * copy button.
 */
final class ConfigSettingsController extends ApiController
{
    public function __construct(
        private readonly ConfigSettings $settings,
        private readonly ChangeFeed $feed,
    ) {}

    /** GET /settings/config — to one of the main shop's admins in the bot, without the database's settings or the webhook secret's hint */
    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, $this->settings->present(Principal::of($request)->isTheOwner()));
    }

    /**
     * PUT /settings/config/{group} — app, database, telegram, mail, sms or advanced, as the screen shows it; the main bot's,
     * moving the Bot API's address, with the owner's current password. The site's address, the main bot's token, @username
     * and webhook secret, and the database are the owner's themselves alone (ConfigSettings::update()).
     *
     * @param array<string, string> $args
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $settings = $this->settings->update($args['group'], $this->input($request), $request);
        $this->feed->configWritten();

        return $this->json($response, $settings);
    }

    /** POST /settings/config/telegram/test — {token?}: whose it is (the kept one when none is typed) */
    public function testTelegram(Request $request, Response $response): Response
    {
        return $this->json($response, ['bot' => $this->settings->testTelegram(Input::text($this->input($request), 'token'))]);
    }

    /** POST /settings/config/database/test — {driver?, …its fields}: a secret left blank is the stored one; the owner's alone, as the save is */
    public function testDatabase(Request $request, Response $response): Response
    {
        return $this->json($response, ['database' => $this->settings->testDatabase($this->input($request), $request)->toArray()]);
    }

    /** POST /settings/config/mail/test — {to}: a short email by the mail settings as saved — or why none goes; the owner's alone, as the save is */
    public function testMail(Request $request, Response $response): Response
    {
        $this->settings->testMail(Input::text($this->input($request), 'to'), $request);

        return $this->json($response, ['sent' => true]);
    }

    /** POST /settings/config/sms/test — {to}: a test code by the SMS settings as saved, and the code sent — or why none went; the owner's alone, as the save is */
    public function testSms(Request $request, Response $response): Response
    {
        return $this->json($response, ['sent' => true] + $this->settings->testSms(Input::text($this->input($request), 'to'), $request));
    }

    /** GET /settings/config/sms/credit — the SMS account's credit by the saved settings (null: its driver tells none) */
    public function smsCredit(Request $request, Response $response): Response
    {
        return $this->json($response, ['credit' => $this->settings->smsCredit()?->toArray()]);
    }

    /** GET /settings/config/cron-url — the trigger's whole address (the screen shows it masked) */
    public function cronUrl(Request $request, Response $response): Response
    {
        return $this->json($response, ['url' => $this->settings->cronUrl()]);
    }
}
