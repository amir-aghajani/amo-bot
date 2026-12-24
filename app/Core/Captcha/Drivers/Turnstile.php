<?php

declare(strict_types=1);

namespace App\Core\Captcha\Drivers;

use App\Core\Captcha\CaptchaAttempt;
use App\Core\Captcha\CaptchaDriver;
use App\Core\Captcha\CaptchaUnavailableException;
use App\Core\Captcha\CaptchaVerdict;
use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Http\AnswerCap;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Cloudflare Turnstile: the page draws the widget with the site key; the token is checked with siteverify using the
 * secret. Cloudflare takes a token once and reports its host and action, both held to the site's. Cloudflare out of
 * reach is a 503; a secret it does not know refuses everyone, which is logged as an error for the owner.
 */
final class Turnstile implements CaptchaDriver
{
    public const SITEVERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** A Cloudflare key: printable Latin characters, no spaces. */
    private const KEY = '/^[\x21-\x7e]+\z/';

    /** The most of an answer read, bytes: siteverify's is a few hundred. */
    private const ANSWER_MOST = 64 * 1024;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly LoggerInterface $logger,
    ) {}

    public function key(): string
    {
        return 'turnstile';
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: $this->key(),
            label: 'Cloudflare Turnstile',
            description: 'ویجت تایید امنیتی Cloudflare. در داشبورد Cloudflare، بخش Turnstile، یک ویجت برای دامنه وب‌سایت بسازید و Site Key و Secret Key آن را اینجا وارد کنید؛ وب‌سایت با Site Key ویجت را نشان می‌دهد و فروشگاه با Secret Key درستی پاسخ آن را از Cloudflare می‌پرسد.',
            form: new Form($this->key(), [
                new Text(
                    'site_key',
                    'site_key',
                    '',
                    label: 'Site Key',
                    max: 64,
                    required: true,
                    pattern: self::KEY,
                    mismatch: 'Site Key را همان‌طور که Cloudflare نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.',
                    spec: new FieldSpec('Site Key', hint: 'عمومی است؛ وب‌سایت ویجت را با آن نشان می‌دهد.', ltr: true),
                ),
                new Secret(
                    'secret_key',
                    'secret_key',
                    '',
                    pattern: '/^[\x21-\x7e]{1,255}\z/',
                    mismatch: 'Secret Key را همان‌طور که Cloudflare نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.',
                    missing: 'Secret Key را هم از Cloudflare وارد کنید.',
                    boundTo: ['site_key' => null],
                    moved: 'با Site Key تازه، Secret Key همان ویجت را هم وارد کنید.',
                    spec: new FieldSpec('Secret Key', hint: 'فقط پیش فروشگاه می‌ماند؛ فروشگاه با آن درستی توکن هر فرم را از Cloudflare می‌پرسد.', ltr: true),
                ),
            ]),
            notes: ['هر توکن فقط یک بار پذیرفته می‌شود، آن هم اگر روی آدرس وب‌سایت یا یکی از Originهای آن گرفته شده باشد.'],
        );
    }

    public function siteKey(array $values): ?string
    {
        return is_string($values['site_key'] ?? null) && $values['site_key'] !== '' ? $values['site_key'] : null;
    }

    public function verify(array $values, CaptchaAttempt $attempt): CaptchaVerdict
    {
        $form = ['secret' => is_string($values['secret_key'] ?? null) ? $values['secret_key'] : '', 'response' => $attempt->token];
        if ($attempt->visitor !== null && $attempt->visitor !== '') {
            $form['remoteip'] = $attempt->visitor;
        }

        try {
            $response = $this->http->request('POST', self::SITEVERIFY, [
                'allow_redirects' => false,
                'headers' => ['Accept' => 'application/json'],
                'form_params' => $form,
            ] + AnswerCap::options(self::ANSWER_MOST, $stopped));
        } catch (GuzzleException $e) {
            $this->logger->warning('Turnstile could not check a website\'s captcha: {message}', ['message' => $e->getMessage()]);

            throw new CaptchaUnavailableException($e);
        }

        $answer = AnswerCap::past($response, self::ANSWER_MOST) ? null : json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($answer) || !is_bool($answer['success'] ?? null)) {
            $this->logger->warning('Turnstile answered a captcha\'s check with {status}, not its JSON', ['status' => $response->getStatusCode()]);

            throw new CaptchaUnavailableException();
        }
        $action = is_string($answer['action'] ?? null) && $answer['action'] !== '' ? $answer['action'] : null;
        $hostname = is_string($answer['hostname'] ?? null) && $answer['hostname'] !== '' ? $answer['hostname'] : null;
        if ($answer['success']) {
            return CaptchaVerdict::held($attempt, $action, $hostname);
        }

        $reasons = is_array($answer['error-codes'] ?? null) ? array_values(array_filter($answer['error-codes'], is_string(...))) : [];
        if (array_intersect($reasons, ['missing-input-secret', 'invalid-input-secret']) !== []) {
            $this->logger->error('Turnstile does not know the website\'s captcha secret: every form that asks a captcha is refused until it is set right in the panel');
        }

        return CaptchaVerdict::refused($reasons === [] ? ['invalid-input-response'] : $reasons, $action, $hostname);
    }
}
