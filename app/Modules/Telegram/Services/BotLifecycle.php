<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Services;

use App\Core\Config\ConfigFile;
use App\Core\Config\Repository as Config;
use App\Core\Http\Urls;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\BotState;
use App\Modules\Telegram\Exceptions\WebhookAddressException;
use Psr\Log\LoggerInterface;

/**
 * How the current bot is wired to Telegram: a webhook or polling (which needs the webhook gone), and the identity
 * Telegram reports. The main bot keeps its webhook secret and @username in config.php, an agent's bot on its row with a
 * webhook address of its own — a new secret each time its webhook is registered after being taken down. An agent's bot
 * handed over later follows the main bot's mode (follow()).
 */
final class BotLifecycle
{
    public const NO_TOKEN = 'No bot token configured (TELEGRAM_BOT_TOKEN in config.php — or set it from the admin settings screen).';

    /**
     * The calls Telegram makes to an agent's bot's webhook at once (setWebhook's max_connections; the main bot keeps
     * Telegram's 40): each holds one of the PHP workers every shop shares while it is served.
     */
    public const AGENT_CONNECTIONS = 4;

    /**
     * Minutes since its poller's last heartbeat within which a bot on no webhook is taken to be polled. Far more than the
     * seconds between two heartbeats: a poller busy with a long run, or started again, still polls — only a bot that no
     * poller serves is to be told by it (hearEverything()).
     */
    private const POLLED_MINUTES = 60;

    public function __construct(
        private readonly BotApi $api,
        private readonly BotState $state,
        private readonly BotHealth $health,
        private readonly ConfigFile $file,
        private readonly Urls $urls,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The public address webhooks are registered under: `$baseUrl` (bot:webhook:set --url), else APP_URL.
     *
     * @throws WebhookAddressException when it is not HTTPS, which Telegram refuses
     */
    public function webhookBase(?string $baseUrl): string
    {
        $base = $this->urls->base($baseUrl);
        if (!str_starts_with($base, 'https://')) {
            throw new WebhookAddressException();
        }

        return $base;
    }

    /**
     * Register the current bot's webhook (an agent's held to AGENT_CONNECTIONS calls at once), making its secret first if
     * missing: the main bot's in config.php, an agent's on its row.
     *
     * @return string The URL registered
     * @throws WebhookAddressException when the URL is not HTTPS, which Telegram refuses
     * @throws TelegramApiException
     */
    public function enableWebhook(?string $baseUrl, bool $dropPending): string
    {
        $base = $this->webhookBase($baseUrl);
        $bot = CurrentBot::get();
        if ($bot->isMain()) {
            $secret = (string) $this->config->get('telegram.webhook_secret', '');
            if ($secret === '') {
                $secret = self::secret();
                $this->file->set('TELEGRAM_WEBHOOK_SECRET', $secret);
            }
            $url = $this->urls->telegramWebhook($secret, $base);
        } else {
            $secret = (string) $bot->webhook_secret;
            if ($secret === '') {
                $secret = self::secret();
                $bot->forceFill(['webhook_secret' => $secret])->save();
            }
            $url = $this->urls->agentWebhook($bot->id, $secret, $base);
        }

        $this->register($url, $secret, $dropPending);

        return $url;
    }

    /**
     * Makes sure Telegram sends the current bot every kind of update the shop reads now: a webhook goes on with the kinds
     * it was registered for, so one registered before a kind was added never brings it. It is then registered again at the
     * address Telegram has for it, nothing queued dropped. Nothing is asked of Telegram for a webhook registered for all of
     * them as this very bot's (another bot's token put in its place has a webhook of its own, or none), nor for a bot a
     * poller serves (POLLED_MINUTES): each poll names them. A bot the shop keeps no webhook of and no poller serves is
     * asked about all the same: Telegram has one where its answer to the registration was lost on the way; where the
     * webhook was taken down, or never registered, it has none, and nothing brings the bot anything.
     *
     * A webhook is taken for this shop's by the secret its address ends with, compared with the one the shop keeps; the
     * rest of the address is not looked at, since bot:webhook:set --url may have named another than APP_URL. So a shop moved
     * to another domain with its config.php still takes the old domain's address for its own and registers it again: after
     * such a move the webhook is to be registered at the new one («ثبت Webhook», bot:webhook:set).
     *
     * @return bool False when that address ends with another secret, or there is none: its updates do not come here
     * @throws TelegramApiException
     */
    public function hearEverything(): bool
    {
        $brought = $this->state->webhookUrl() === null
            ? $this->state->heartbeatAt()?->gt(now()->subMinutes(self::POLLED_MINUTES)) === true
            : $this->state->webhookUpdates() === $this->updates();
        if ($brought) {
            return true;
        }
        $bot = CurrentBot::get();
        $secret = $bot->isMain() ? (string) $this->config->get('telegram.webhook_secret', '') : (string) $bot->webhook_secret;
        $url = (string) ($this->api->getWebhookInfo()['url'] ?? '');
        // Main bot's or agent's, the address ends in the secret (Urls).
        if ($secret === '' || !str_ends_with($url, '/' . $secret)) {
            return false;
        }
        $this->register($url, $secret, dropPending: false);

        return true;
    }

    /**
     * Take the current bot's webhook down (Telegram allows polling only without one). An agent's bot forgets its secret
     * once Telegram has taken the webhook down, so the next one registered (enableWebhook()) gets a new one in the same
     * step: «برداشتن Webhook» then «ثبت Webhook» renew every agent's secret — one an old backup carried, say. The main
     * bot's stays in config.php, renewed from its own field. Refused, nothing is forgotten: the webhook may still be
     * Telegram's, and registering it again puts it right.
     *
     * @throws TelegramApiException
     */
    public function disableWebhook(bool $dropPending): void
    {
        $this->api->deleteWebhook($dropPending);
        $this->state->webhookCleared();
        $bot = CurrentBot::get();
        if (!$bot->isMain() && $bot->exists && $bot->webhook_secret !== null) {
            $bot->forceFill(['webhook_secret' => null])->save();
        }
    }

    /**
     * Ask Telegram who the current bot is and keep it (the main bot's @username in config.php, an agent's on its row);
     * returns the username.
     *
     * @throws TelegramApiException
     */
    public function rememberIdentity(): string
    {
        $me = $this->api->identity();

        $bot = CurrentBot::get();
        if ($bot->isMain()) {
            $this->rememberMainUsername($me['username']);
        } elseif ($bot->exists) {
            $bot->forceFill([
                'username' => $me['username'] !== '' ? $me['username'] : $bot->username,
                'title' => $me['name'] !== '' ? $me['name'] : $bot->title,
            ])->save();
        }

        return $me['username'];
    }

    /**
     * An agent's bot handed over (or given a new token) follows the main bot's mode: its own webhook when the shop runs
     * on webhooks, none otherwise (bot:poll takes it up). A refusal is kept on its row (BotHealth).
     */
    public function follow(Bot $bot): void
    {
        $webhooks = CurrentBot::run(Bot::MAIN, fn(): bool => $this->state->webhookUrl() !== null);

        try {
            CurrentBot::run($bot, function () use ($webhooks): void {
                $webhooks ? $this->enableWebhook(null, false) : $this->disableWebhook(false);
            });
        } catch (TelegramApiException | WebhookAddressException $e) {
            // A refusal that keeps the bot from running is BotHealth's to log and keep; anything else is a warning here.
            if (!($e instanceof TelegramApiException && $this->health->refused($bot, $e))) {
                $this->logger->warning('Bot #{bot} could not follow the shop\'s webhook mode: {message}', ['bot' => $bot->id, 'message' => $e->getMessage()]);
            }
        }
    }

    /** @throws TelegramApiException */
    private function register(string $url, string $secret, bool $dropPending): void
    {
        $updates = $this->updates();
        $this->api->setWebhook($url, $secret, $updates, $dropPending, CurrentBot::isMain() ? null : self::AGENT_CONNECTIONS);
        $this->state->webhookSet($url, $updates);
    }

    /** @return list<string> The kinds of update the shop reads */
    private function updates(): array
    {
        return array_values((array) $this->config->get('telegram.allowed_updates', []));
    }

    private function rememberMainUsername(string $username): void
    {
        if ($username === '' || $this->file->get('TELEGRAM_BOT_USERNAME') === $username) {
            return;
        }

        try {
            $this->file->set('TELEGRAM_BOT_USERNAME', $username);
        } catch (\RuntimeException $e) {
            $this->logger->warning('The bot\'s @username could not be written to config.php: {message}', ['message' => $e->getMessage()]);
        }
    }

    private static function secret(): string
    {
        return bin2hex(random_bytes(24));
    }
}
