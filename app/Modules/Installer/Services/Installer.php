<?php

declare(strict_types=1);

namespace App\Modules\Installer\Services;

use App\Core\Application;
use App\Core\Config\ConfigFile;
use App\Core\Config\ConfigValues;
use App\Core\Database\DatabaseManager;
use App\Core\Database\DatabaseVersion;
use App\Core\Database\Drivers\ProbeFailedException;
use App\Core\Database\Schema;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\FieldType;
use App\Core\Http\LongRunning;
use App\Core\Installation;
use App\Core\Scheduling\Budget;
use App\Core\Security\Encrypter;
use App\Modules\Auth\Credentials;
use App\Modules\Auth\Services\AdminAccount;
use App\Modules\Settings\Services\ConfigSettings;
use App\Modules\Settings\Services\DatabaseSettings;
use App\Modules\Telegram\Api\BotTokenException;
use App\Support\Input;
use App\Support\Requirements;
use Psr\Log\LoggerInterface;

/**
 * The web installer's steps — the only way to install a shop, since shared hosting has no shell: requirements,
 * config.php with its own APP_KEY, the database (written only once it answers) and its tables, the owner's login, the
 * shop's name and address (and the bot's token), then the lock. Each step can be repeated until the lock is written.
 */
final class Installer
{
    /** Seconds a request makes tables for before it leaves the rest to the next: well within a web server's half minute. */
    private const TABLES_SECONDS = 15;

    public function __construct(
        private readonly ConfigFile $file,
        private readonly ConfigSettings $settings,
        private readonly DatabaseSettings $database,
        private readonly Schema $schema,
        private readonly AdminAccount $admin,
        private readonly Requirements $requirements,
        private readonly Installation $installation,
        private readonly InstallKey $key,
        private readonly DatabaseVersion $tables,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return array<string, mixed> The installation's status, step by step */
    public function status(): array
    {
        $requirements = $this->requirements->check();
        $file = $this->file->all();
        $text = static fn(string $key): string => is_scalar($file[$key] ?? null) ? (string) $file[$key] : '';

        return [
            'requirements' => $requirements,
            'ready' => Requirements::met($requirements),
            'database' => $this->database((new ConfigValues($file))->prefixed('DB_')),
            'admin' => ['configured' => $this->admin->configured(), 'username' => $this->admin->username()],
            'site' => ['name' => $text('APP_NAME'), 'url' => $text('APP_URL')],
            'telegram' => ['configured' => $text('TELEGRAM_BOT_TOKEN') !== '', 'username' => $text('TELEGRAM_BOT_USERNAME')],
        ];
    }

    /**
     * Write the database settings once the probe answers. A blank secret means empty here (a local MySQL often has no
     * password): the installer shows nothing kept.
     *
     * @param array<string, mixed> $input {driver?, …the driver's fields}
     * @throws ValidationException
     */
    public function saveDatabase(array $input): void
    {
        $this->prepareConfigFile();
        foreach ($this->database->chosen($input)->describe()->form->fields as $field) {
            if ($field->type() === FieldType::Secret && Input::text($input, $field->name) === '') {
                $input['clear_' . $field->name] = true;
            }
        }
        $this->settings->saveDatabase($input);
    }

    /**
     * Make the tables the database lacks, and finish the one an earlier request was cut short in — in a request after the one
     * that wrote config.php, so it runs on the new one. What takes longer than TABLES_SECONDS is left for the next request
     * (the status says not every table is there). A database of an older version of the shop's gets none: its upgrades make
     * them, and what its rows need with them.
     *
     * @throws ValidationException
     */
    public function createTables(): void
    {
        if (!$this->database((new ConfigValues($this->file->all()))->prefixed('DB_'))['connected']) {
            throw ValidationException::on('tables', 'اول دیتابیس را وصل کنید.');
        }

        try {
            if ($this->older() === null) {
                $until = Budget::now() + LongRunning::share(self::TABLES_SECONDS);
                $this->schema->create(static fn(): bool => Budget::now() >= $until);
            }
        } catch (\PDOException $e) {
            // The database's own words (a missing privilege, a full disk) are what the owner fixes it by.
            $this->logger->error('The tables could not be made: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            throw ValidationException::on('tables', 'ساختن جدول‌ها ناموفق بود: ' . $e->getMessage());
        }
    }

    /**
     * Save the owner's panel login.
     *
     * @param array<string, mixed> $input {username, password, password_confirmation}
     * @throws ValidationException
     */
    public function saveAdmin(array $input): void
    {
        [$credentials, $errors] = Credentials::fromInput($input);
        ValidationException::ifAny($errors);

        $this->admin->save($credentials);
    }

    /**
     * Save the shop's name and address, and the bot's token when given (once Telegram knows it).
     *
     * @param array<string, mixed> $input {name, url, token?}
     * @throws ValidationException|BotTokenException
     */
    public function saveSite(array $input): void
    {
        $this->prepareConfigFile();
        $this->settings->saveSite($input);

        $token = Input::text($input, 'token');
        if ($token !== '') {
            $this->settings->saveBotToken($token);
        }
    }

    /**
     * Write the lock and delete the key: the installer is gone and the panel signs in from now on. A config.php that came
     * by hand with its database already set gets its APP_KEY here at the latest: no shop is left without one. The lock says
     * the version the database is really at: an older one's upgrades wait for the owner's first sign-in, the shop held.
     *
     * @throws ValidationException when a step the shop cannot run without is not done
     */
    public function finish(): void
    {
        $this->prepareConfigFile();
        $status = $this->status();

        $errors = [];
        if (!$status['ready']) {
            $errors['requirements'][] = 'پیش‌نیازهای سرور کامل نیست.';
        }
        if (!$status['database']['tables']) {
            $errors['tables'][] = 'دیتابیس وصل نیست یا جدول‌هایش ساخته نشده است.';
        }
        if (!$status['admin']['configured']) {
            $errors['admin'][] = 'نام کاربری و رمز ورود پنل تعیین نشده است.';
        }
        ValidationException::ifAny($errors);

        try {
            $this->installation->markInstalled($status['database']['older'] ?? Application::VERSION);
        } catch (\RuntimeException $e) {
            $this->logger->error('The installation lock could not be written: {message}', ['message' => $e->getMessage()]);

            throw ValidationException::on('requirements', 'فایل پایان نصب در پوشه storage نوشته نشد.');
        }
        $this->key->forget();
    }

    /**
     * Make config.php with an APP_KEY of its own, when it has none.
     *
     * @throws ValidationException when it cannot be made or written
     */
    private function prepareConfigFile(): void
    {
        $key = $this->file->get('APP_KEY');
        if (is_string($key) && $key !== '') {
            return;
        }

        try {
            $this->file->set('APP_KEY', Encrypter::generateKey());
        } catch (\RuntimeException $e) {
            $this->logger->error('{file} could not be written: {message}', ['file' => $this->file->path(), 'message' => $e->getMessage()]);

            throw ValidationException::on('file', ConfigFile::UNWRITABLE);
        }
    }

    /**
     * The database step: its settings, whether a database answers, whether every table is there — or an older version's,
     * which one (older()). Nothing is probed before config.php names a driver and a database: until then the settings are
     * what the form suggests, and the step is to do.
     *
     * @param array<string, string> $config config.php's DB_* settings
     * @return array<string, mixed>
     */
    private function database(array $config): array
    {
        $state = $this->database->present() + ['connected' => false, 'tables' => false, 'older' => null, 'error' => null];
        if (!isset($config['DB_CONNECTION']) || ($this->database->knows($config['DB_CONNECTION']) && !DatabaseManager::names($config))) {
            return $state;
        }

        try {
            $this->database->probe($config);
        } catch (ProbeFailedException $e) {
            return ['error' => $e->getMessage()] + $state;
        }

        $state['connected'] = true;
        try {
            $state['older'] = $this->older();
            $state['tables'] = $state['older'] !== null || $this->schema->isWhole();
        } catch (\PDOException) {
            // This process still runs on the database it started with, which may not answer; the next request reads
            // the one config.php names now.
        }

        return $state;
    }

    /**
     * The version of the shop's the database holds already, when it is older than the app's (storage/ lost, or not copied to
     * a new host): no fresh installation. Null for an empty database, one an installation was cut short on, or one at the
     * app's version.
     */
    private function older(): ?string
    {
        $version = $this->tables->isShop() ? $this->tables->read() : Application::VERSION;

        return $version === Application::VERSION ? null : $version;
    }
}
