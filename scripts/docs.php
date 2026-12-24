<?php

declare(strict_types=1);

/*
 * The documentation's tool. docs/ is the one tree the repository's own view, GitHub's wiki and GitHub Pages (Docsify,
 * docs/index.html) all read: flat Markdown pages, one a subject, linked to each other as `[words](Page-Name.md)` or
 * `(Page-Name.md#anchor)` — English at the top of docs/, each other language of LANGUAGES in its own folder (docs/fa/)
 * with the same pages under the same names, its own _Sidebar.md and _Footer.md.
 *
 *   php scripts/docs.php               # write what is generated from the code — the config.php and bot texts
 *                                      # references, the API's references and docs/openapi.json — and the line atop each
 *                                      # page that links its other languages' versions
 *   php scripts/docs.php --check       # fail while a generated page is stale, or a link, a page or a translation is
 *                                      # wrong (CI runs it); list the pages each language has not translated yet
 *   php scripts/docs.php --check --require-translations
 *                                      # the same, and fail while a language lacks a page English has
 *   php scripts/docs.php --wiki <dir>  # write the tree as GitHub's wiki has it into a checkout of <repo>.wiki
 *
 * A generated page says so at its top and is never edited by hand: change what it is made from, then run the script.
 * The check also follows every link between pages — to the page and to its heading, under the anchor GitHub gives it
 * (and Docsify: docs/index.html gives every heading GitHub's) —, holds every page to its name's form and to its
 * language's sidebar, every translation to its English page and to its language's direction, every link of README.md,
 * and the release notes (docs/Releases.md, each release's text on GitHub) to no @name outside code. The wiki's form is
 * the same pages with their links to each other written without `.md`, a language's in its folder under names of their
 * own (fa/fa-Page-Name.md: the wiki's page names are one namespace); .github/workflows/wiki.yml publishes it.
 */

use App\Core\Application;
use App\Core\Config\ConfigKeys;
use App\Core\Drivers\Driver;
use App\Core\Drivers\Registry;
use App\Core\Forms\Fields\Field;
use App\Core\Support\Files;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\TextCatalog;
use App\Modules\Telegram\Texts\TextKind;
use DI\Container;
use Tests\Support\ApiDescription;

if (PHP_SAPI !== 'cli') {
    exit;
}

// By its path: the wiki's workflow runs this script on a checkout without vendor/.
require_once __DIR__ . '/../app/Core/Support/Files.php';

/**
 * The documentation's languages besides English, which is the tree's own (docs/): by its code — the folder of docs/
 * its pages are in —, its name as its readers write it (the words of the links to its pages atop the other versions)
 * and its direction. docs/index.html lists the same languages (the check compares them).
 */
const LANGUAGES = ['fa' => ['name' => 'فارسی', 'dir' => 'rtl']];

/** English's name, in the line atop a translated page that links its English version. */
const ENGLISH = 'English';

$root = dirname(__DIR__);
$docs = $root . '/docs';
$options = getopt('', ['check', 'require-translations', 'wiki:']) ?: [];

if (isset($options['check'])) {
    [$translations, $notes] = languageProblems($docs, isset($options['require-translations']));
    $problems = [...stalePages($root, $docs), ...linkProblems($root, $docs), ...mentionProblems($docs), ...$translations];
    foreach ($notes as $note) {
        fwrite(STDOUT, $note . "\n");
    }
    foreach ($problems as $problem) {
        fwrite(STDERR, $problem . "\n");
    }
    if ($problems !== []) {
        fwrite(STDERR, sprintf("\n%d problem(s) in the documentation.\n", count($problems)));
        exit(1);
    }
    fwrite(STDOUT, "The documentation is current, and every link leads somewhere.\n");
    exit(0);
}

if (isset($options['wiki'])) {
    if (!is_string($options['wiki'])) {
        fail('--wiki takes one folder: the checkout of the wiki.');
    }
    exportWiki($root, $docs, $options['wiki']);
    exit(0);
}

foreach (languageLineFixes(pages($docs)) as $page => $markdown) {
    writeFile($docs . '/' . $page, $markdown);
    fwrite(STDOUT, "Wrote docs/{$page} (the line to its other languages)\n");
}
foreach (generatedPages($root) as $name => $markdown) {
    if (readPage($docs . '/' . $name) !== $markdown) {
        writeFile($docs . '/' . $name, $markdown);
        fwrite(STDOUT, "Wrote docs/{$name}\n");
    }
}

// --- the generated pages ---------------------------------------------------------------------------------------------

/**
 * Every file written from the code, by its name in docs/. Each generator returns the files it writes.
 *
 * @return array<string, string>
 */
function generatedPages(string $root): array
{
    require_once $root . '/vendor/autoload.php';

    $container = bootApplication($root)->container();

    return [
        ...configReference($container),
        ...botTextsReference(),
        ...apiReference(),
    ];
}

/**
 * The app as the generators read it: booted on a configuration of its own — an in-memory SQLite database, a throwaway
 * key —, never on this machine's config.php nor its database.
 */
function bootApplication(string $root): Application
{
    $config = tempnam(sys_get_temp_dir(), 'amobot-docs-');
    if ($config === false) {
        fail('Could not make a scratch config.php in the system\'s temporary folder.');
    }
    $settings = [
        'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'LOG_LEVEL' => 'error',
    ];
    writeFile($config, '<?php return ' . var_export($settings, true) . ";\n");

    try {
        return Application::boot($root, $config);
    } finally {
        unlink($config);
    }
}

/**
 * docs/Config-Reference.md: every setting config.php may hold, by section, as the file lists them (ConfigKeys::SECTIONS)
 * — its default and its description —, and after the setting that names a driver, each driver's own settings as its form
 * describes them (the database's DB_*, the mail's MAIL_*, the SMS's SMS_*).
 *
 * @return array<string, string>
 */
function configReference(Container $container): array
{
    // The registries whose drivers keep their settings in config.php, by the setting that names the driver.
    $drivers = ['DB_CONNECTION' => 'database.drivers', 'MAIL_TRANSPORT' => 'mail.drivers', 'SMS_DRIVER' => 'sms.drivers'];

    $lines = [
        generatedNotice('App\Core\Config\ConfigKeys::SECTIONS and the forms of the drivers registered in bootstrap/container.php'),
        '# config.php reference',
        '',
        'Every setting `config.php` can hold, by section, in the order the file lists them: its default (used while the file',
        'does not set it) and what it is for (the same text the file shows above the setting). After a setting that picks a',
        'driver (`DB_CONNECTION`, `MAIL_TRANSPORT`, `SMS_DRIVER`) come each driver\'s own settings, as the panel shows them.',
        '[Configuration](Configuration.md) explains how the file is created, edited and protected.',
    ];

    foreach (ConfigKeys::SECTIONS as $section => $settings) {
        $lines = [...$lines, '', '## ' . $section, '', '| Setting | Default | What it is |', '|---|---|---|'];
        foreach ($settings as $key => [$default, $words]) {
            $lines[] = '| `' . $key . '` | `' . phpValue($default) . '` | ' . cell(str_replace("\n", ' ', $words)) . ' |';
        }
        foreach (array_intersect_key($drivers, $settings) as $key => $registry) {
            $lines = [...$lines, ...driverSettings($key, registry($container, $registry))];
        }
    }

    return ['Config-Reference.md' => implode("\n", $lines) . "\n"];
}

/**
 * The settings of each driver `$setting` may name, under a heading of its own.
 *
 * @param Registry<Driver> $registry
 * @return list<string>
 */
function driverSettings(string $setting, Registry $registry): array
{
    $lines = [];
    foreach ($registry->all() as $driver) {
        $descriptor = $driver->describe();
        $lines = [
            ...$lines,
            '',
            '### The ' . $driver->key() . ' driver',
            '',
            '`\'' . $setting . '\' => \'' . $driver->key() . '\'` — «' . $descriptor->label . '»: «' . $descriptor->description . '»'
                . ($descriptor->notes === [] ? '' : ' (' . implode('؛ ', array_map(static fn(string $note): string => '«' . $note . '»', $descriptor->notes)) . ')'),
        ];
        if ($descriptor->form->fields === []) {
            $lines = [...$lines, '', 'It has no settings of its own.'];

            continue;
        }
        $lines = [...$lines, '', '| Setting | Default | In the panel |', '|---|---|---|'];
        $keys = [];
        foreach ($descriptor->form->fields as $field) {
            $keys[$field->name] = $field->key;
        }
        foreach ($descriptor->form->fields as $field) {
            $lines[] = '| `' . $field->key . '` | `' . phpValue($field->default) . '` | ' . cell(fieldWords($field, $keys)) . ' |';
        }
    }

    return $lines;
}

/**
 * What the panel says of a driver's field: its label and hint, the values it takes, its bounds, when it is shown.
 *
 * @param Field<mixed> $field
 * @param array<string, string> $keys The form's settings by field name
 */
function fieldWords(Field $field, array $keys): string
{
    $described = $field->describe();
    $words = ['«' . $described['label'] . '»' . ($described['hint'] === null ? '' : ' — «' . $described['hint'] . '»')];
    if ($described['options'] !== []) {
        $words[] = 'one of ' . implode(', ', array_map(static fn(array $option): string => '`' . $option['value'] . '` («' . $option['label'] . '»)', $described['options']));
    }
    if ($described['min'] !== null && $described['max'] !== null) {
        $words[] = 'from ' . $described['min'] . ' to ' . $described['max'] . ($described['unit'] === null ? '' : ' («' . $described['unit'] . '»)');
    }
    foreach ((array) $described['when'] as $name => $values) {
        $words[] = 'only while `' . ($keys[$name] ?? $name) . '` is ' . implode(' or ', array_map(static fn(string $value): string => '`' . $value . '`', (array) $values));
    }
    if ($described['required']) {
        $words[] = 'required';
    }
    if ($described['secret']) {
        $words[] = 'a secret: the panel never shows it, and leaving it blank keeps the stored value';
    }
    if ($described['advanced']) {
        $words[] = 'under «تنظیمات پیشرفته»';
    }

    return implode('; ', $words) . '.';
}

/**
 * docs/Bot-Texts-Reference.md: every text the bot says to a customer, by its group on the «متن‌های ربات» screen
 * (Telegram\Texts\TextCatalog) — its key, title, kind, where the customer meets it and the variables it is filled with.
 *
 * @return array<string, string>
 */
function botTextsReference(): array
{
    $kinds = [
        TextKind::Message->value => 'A message the bot sends.',
        TextKind::Caption->value => 'The caption of the QR card a service is delivered with.',
        TextKind::Popup->value => 'The short notice a tapped button shows.',
        TextKind::Button->value => 'A button\'s label.',
        TextKind::Part->value => 'A piece included in other texts (a status, a note, a hint under a screen); if emptied, it is left out.',
    ];

    $lines = [
        generatedNotice('App\Modules\Telegram\Texts\TextCatalog'),
        '# Bot texts reference',
        '',
        'Everything the bot says to a customer is one of these texts. The owner, or an agent in their own shop, can reword any',
        'of them on the panel\'s «متن‌های ربات» screen, which shows each text\'s title and where the customer sees it, and',
        'validates every wording before saving it ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md)). Variables are',
        'filled in when a text is sent; a required variable cannot be left out of a wording. Words in «» are the panel\'s labels.',
        '',
        '## Kinds',
        '',
        'A text\'s kind decides what it may contain: Telegram HTML (and premium emoji) in a message, a caption or a part; plain',
        'text in a popup or a button, whose one tag is a premium emoji — a button\'s, at the start of its label, is its icon; a',
        'popup shows each as its plain emoji. Length is counted as Telegram counts it: the visible text, without tags.',
        '',
        '| Kind | Where it is used | Telegram HTML | Maximum length |',
        '|---|---|---|---|',
    ];
    foreach (TextKind::cases() as $kind) {
        $lines[] = '| `' . $kind->value . '` | ' . $kinds[$kind->value] . ' | ' . ($kind->html() ? 'yes' : 'no') . ' | ' . $kind->limit() . ' |';
    }

    $lines = [
        ...$lines,
        '',
        '## Variables',
        '',
        'A variable means the same in every text that offers it; a text may describe it differently (shown beside it below).',
        'The example is the value the panel\'s preview uses.',
        '',
        '| Variable | What it holds | Example |',
        '|---|---|---|',
    ];
    foreach (TextCatalog::VARIABLES as $name => [$meaning, $sample]) {
        $lines[] = '| `%' . $name . '%` | «' . cell($meaning) . '» | ' . cell(htmlspecialchars($sample, ENT_NOQUOTES)) . ' |';
    }

    // An agent's shop neither lists nor rewords what only the main bot says (its agency's texts), nor the main shop what
    // only an agent's bot says (its selling suspended).
    $agentShop = (new Bot())->forceFill(['id' => Bot::MAIN + 1]);
    foreach (TextCatalog::GROUPS as $group => $title) {
        $texts = array_values(array_filter(BotText::cases(), static fn(BotText $text): bool => TextCatalog::spec($text)->group === $group));
        $lines = [...$lines, '', '## Group: ' . $group, '', '«' . $title . '» on the screen.', '', '| Text | Title | Kind | Where the customer sees it | Variables |', '|---|---|---|---|---|'];
        foreach ($texts as $text) {
            $spec = TextCatalog::spec($text);
            $variables = [];
            foreach ($spec->variables as $name => $own) {
                $variables[] = '`%' . $name . '%`' . ($own === null ? '' : ' («' . $own . '»)') . (in_array($name, $spec->required, true) ? ' (required)' : '');
            }
            $mainOnly = !CurrentBot::run($agentShop, static fn(): bool => TextCatalog::says($text));
            $agentOnly = !CurrentBot::run(Bot::MAIN, static fn(): bool => TextCatalog::says($text));
            $lines[] = '| `' . $text->value . '` | «' . cell($spec->title) . '»' . ($mainOnly ? ' (main bot only)' : '') . ($agentOnly ? " (agents' bots only)" : '') . ' | `' . $spec->kind->value . '` | «' . cell($spec->description) . '» | ' . ($variables === [] ? '—' : cell(implode(', ', $variables))) . ' |';
        }
    }

    return ['Bot-Texts-Reference.md' => implode("\n", $lines) . "\n"];
}

/**
 * The API's reference — resources/api/openapi.yaml as the app is held to it, every operation the shop's admins also have
 * on its website given its own path there (Tests\Support\ApiDescription::expanded(), the one place those are made) —, a
 * page an audience: the Store API for the shops' websites, its admin API for their admins, the panels' API for
 * contributors. Each operation with who may call it, its parameters, its body field by field and its answers; the shapes
 * the answers are made of on the page that alone reaches them, the ones several reach once on API-Schemas.md with the
 * answers the description names; and the expanded description itself as docs/openapi.json, for Swagger UI, Redoc or a
 * client generator.
 *
 * @return array<string, string>
 */
function apiReference(): array
{
    $api = ApiDescription::expanded();
    $shared = 'API-Schemas.md';

    $operations = apiOperations($api);
    $inlined = inlinedSchemas($api);
    $reached = [];
    foreach ($operations as $operation) {
        foreach (schemasReached($api, $operation, $inlined) as $name) {
            $reached[$name][$operation['page']] = true;
        }
    }
    // Where each shape is documented: on the one page that reaches it, else once on the shared page.
    $homes = array_map(static fn(array $pages): string => count($pages) === 1 ? (string) array_key_first($pages) : $shared, $reached);
    ksort($homes, SORT_STRING);

    $files = [];
    foreach (apiPages($api) as $file => $page) {
        $link = apiLink($homes, $file);
        $lines = [generatedNotice('resources/api/openapi.yaml, as tests/Support/ApiDescription.php expands it'), '# ' . $page['title'], '', ...$page['intro']];
        foreach ($page['sections'] as $section => [$heading, $about]) {
            $here = array_values(array_filter($operations, static fn(array $operation): bool => $operation['page'] === $file && $operation['section'] === $section));
            $lines = [...$lines, '', '## ' . $heading, '', $about, '', '| Operation | What it does |', '|---|---|'];
            foreach ($here as $operation) {
                $lines[] = '| [`' . $operation['heading'] . '`](#' . githubSlug($operation['heading']) . ') | ' . cell(apiText(apiGist($operation['op']['summary'] ?? ''))) . ' |';
            }
            foreach ($here as $operation) {
                $lines = [...$lines, '', ...apiOperation($api, $operation, $link, $inlined, $shared)];
            }
        }
        $lines = [...$lines, ...apiSchemaSections($api, array_keys(array_filter($homes, static fn(string $home): bool => $home === $file)), $link, $inlined)];
        $files[$file] = implode("\n", $lines) . "\n";
    }

    $link = apiLink($homes, $shared);
    $lines = [
        generatedNotice('resources/api/openapi.yaml, as tests/Support/ApiDescription.php expands it'),
        '# API schemas',
        '',
        'The schemas used by more than one API reference page (the [Store API](Store-API-Reference.md), its',
        '[admin API](Store-Admin-API-Reference.md) and the [panels\' API](Panels-API-Reference.md)), each documented once, and',
        'the shared responses many operations use (an error, a picture). A schema only one page uses is documented on that',
        'page. Every object is closed: an answer has exactly the fields listed (each one present, `null` where its type',
        'allows), and a request may send only these fields.',
        '',
        '## Responses',
    ];
    foreach ($api['components']['responses'] as $name => $response) {
        $lines = [...$lines, '', '### Response: ' . $name, '', apiText($response['description'] ?? ''), ''];
        foreach ($response['headers'] ?? [] as $header => $about) {
            $lines[] = '- Header `' . $header . '`' . (($about['required'] ?? false) === true ? ' (always)' : '') . ': ' . apiText($about['description'] ?? '');
        }
        $lines[] = '- Body: ' . apiContent($response, $link) . '.';
    }
    $lines = [...$lines, ...apiSchemaSections($api, array_keys(array_filter($homes, static fn(string $home): bool => $home === $shared)), $link, $inlined)];
    $files[$shared] = implode("\n", $lines) . "\n";

    $files['openapi.json'] = json_encode(apiJson($api), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

    return $files;
}

/**
 * The description as JSON writes it: YAML's empty mapping is an empty PHP array, which JSON would write as a list — an
 * operation's security requirement that asks nothing (`{}`: a bearer token optional), or a mapping of the description's
 * own left empty, is written as the object it is.
 */
function apiJson(mixed $node, string $key = ''): mixed
{
    if (!is_array($node)) {
        return $node;
    }
    if ($node === []) {
        return in_array($key, ['requirement', 'paths', 'components', 'schemas', 'responses', 'properties', 'content', 'headers'], true) ? new \stdClass() : [];
    }
    $json = [];
    foreach ($node as $name => $value) {
        $json[$name] = apiJson($value, $key === 'security' ? 'requirement' : (string) $name);
    }

    return $json;
}

/**
 * The reference's pages for the operations, by their file: each its title, what its intro says — the parameters every
 * operation of it takes, documented there once from the description — and its sections in order, each a heading and a line.
 *
 * @param array<string, mixed> $api
 * @return array<string, array{title: string, intro: list<string>, sections: array<string, array{0: string, 1: string}>}>
 */
function apiPages(array $api): array
{
    $store = apiParameterTable($api, ['Store']);
    $grant = $api['components']['schemas']['StaffGrant'];

    return [
        'Store-API-Reference.md' => [
            'title' => 'Store API reference',
            'intro' => [
                'Every operation of the Store API, the API of a shop\'s website: who may call it, its parameters, its body field',
                'by field and its answers, followed by the schemas its answers use. The shop\'s Telegram mini app calls the same',
                'API under a store key of its own; an operation only one of the two has says so (**Door**, `x-door` in the',
                'description). How to use it (signing in, buying, idempotency keys, which errors to handle) is explained on the',
                '[Store API](Store-API.md) pages; the operations for the shop\'s admins are in the',
                '[admin API reference](Store-Admin-API-Reference.md). The source is',
                '`resources/api/openapi.yaml`; the same description as one JSON file, for Swagger UI, Redoc or a client',
                'generator, is `docs/openapi.json` ([on GitHub](https://github.com/amir-aghajani/amo-bot/blob/main/docs/openapi.json)).',
                '',
                'Paths are relative to the website\'s base address, `{APP_URL}/api/store/v1/{store}`',
                '([the base address](Store-API.md#the-base-address)):',
                '',
                ...$store,
                '',
                'Every operation may also return the common error shape ([errors](Store-API.md#errors)). Objects are closed',
                '([API schemas](API-Schemas.md)).',
                '',
                '## The customer scheme',
                '',
                apiText($api['components']['securitySchemes']['customer']['description']),
            ],
            'sections' => [
                'public' => ['Public', 'Anyone can call these; only the store key is needed.'],
                'customer' => ['Signed-in customer', 'For the signed-in customer, with their bearer token ([the customer scheme](#the-customer-scheme)).'],
            ],
        ],
        'Store-Admin-API-Reference.md' => [
            'title' => 'Admin API reference',
            'intro' => [
                'The API a shop\'s website offers its admins: the panels\' daily-work operations that admins may also use (marked',
                '`x-staff` in the description; the tests give each one its path here). How a website signs its admins in and uses',
                'this API is explained in [the shop\'s admins](Store-API-Admins.md). Each operation answers as in the panels',
                '([the panels\' API](Panels-API-Reference.md)), but here it needs an admin\'s bearer token',
                '([the customer scheme](Store-API-Reference.md#the-customer-scheme)) whose sign-in is at most 12 hours old',
                '(counted from the sign-in, or from the last `POST /me/reauthenticate`). A refusal at the door is a `403`',
                '([StaffRefused](API-Schemas.md#response-staffrefused)).',
                '',
                'Paths are relative to the website\'s base address plus `/admin`, `{APP_URL}/api/store/v1/{store}/admin`:',
                '',
                ...$store,
                '',
                'Every operation may also return the common error shape ([errors](Store-API.md#errors)). Objects are closed',
                '([API schemas](API-Schemas.md)).',
                '',
                '## Grants',
                '',
                'The website\'s `staff_grants` setting holds any of '
                    . implode(', ', array_map(static fn(string $value): string => '`' . $value . '`', $grant['enum'])) . '. '
                    . apiText($grant['description']),
                'An operation that needs a grant says which, and also needs a sign-in from the last 15 minutes, as approving a payment',
                'does without a grant (`x-staff-recent`).',
            ],
            'sections' => [
                'admin' => ['Operations', 'The shop\'s daily work; each operation answers like its panel counterpart (linked).'],
            ],
        ],
        'Panels-API-Reference.md' => [
            'title' => 'Panels\' API reference',
            'intro' => [
                'The panels\' JSON API, for contributors: every operation the owner\'s panel (`/api/admin/…`) and an agent\'s',
                'panel (`/api/agent/…`) call, the web installer\'s (`/api/install/…`), and the two public ones. The panels\'',
                'TypeScript types are generated from this description (`pnpm api:types`), and the tests check every request and',
                'answer against it ([Extending](Extending.md#a-panel-screen-and-its-api)).',
                '',
                'Panel requests carry the session cookie; every operation needs the panel\'s sign-in, except signing in and login',
                'recovery. A request that changes something also sends `X-Requested-With: XMLHttpRequest` (the CSRF guard). The',
                'parameters every panel operation takes:',
                '',
                ...apiParameterTable($api, ['Panel', 'Shop']),
                '',
                'Every operation may also return the common error shape. Objects are closed ([API schemas](API-Schemas.md)).',
            ],
            'sections' => [
                'both' => ['Both panels', 'Screens both panels have: `{panel}` is `admin` in the owner\'s panel and `agent` in an agent\'s. An operation the website\'s admins can also use says so.'],
                'owner' => ['The owner\'s panel', 'Operations only the owner\'s panel has.'],
                'agent' => ['An agent\'s panel', 'Operations only an agent\'s panel has.'],
                'installer' => ['The web installer', 'Available only until the shop is installed; each request needs the install key (`X-Install-Key`: the text of storage/install-key.txt, which the first request creates).'],
                'installation' => ['The installation', 'Anyone can call these.'],
            ],
        ],
    ];
}

/**
 * Every operation of the description, in its order, with the page and the section it is documented in, its heading (its method
 * and its path under the page's base) and its parameters as it takes them.
 *
 * @param array<string, mixed> $api
 * @return list<array{page: string, section: string, heading: string, path: string, method: string, op: array<string, mixed>, parameters: list<array<string, mixed>>}>
 */
function apiOperations(array $api): array
{
    // A shop's website's base address in the description, the admins' paths under it at ApiDescription::STAFF.
    $store = '/api/store/v1/{store}';
    $operations = [];
    foreach ($api['paths'] as $path => $item) {
        foreach ($item as $method => $op) {
            if (!in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                continue;
            }
            [$page, $section, $base] = match (true) {
                str_starts_with($path, ApiDescription::STAFF . '/') => ['Store-Admin-API-Reference.md', 'admin', ApiDescription::STAFF],
                $path === $store || str_starts_with($path, $store . '/') => ['Store-API-Reference.md', apiSignedIn($op) ? 'customer' : 'public', $store],
                str_starts_with($path, ApiDescription::PANELS . '/') => ['Panels-API-Reference.md', 'both', ''],
                str_starts_with($path, '/api/admin/') => ['Panels-API-Reference.md', 'owner', ''],
                str_starts_with($path, '/api/agent/') => ['Panels-API-Reference.md', 'agent', ''],
                str_starts_with($path, '/api/install') => ['Panels-API-Reference.md', 'installer', ''],
                default => ['Panels-API-Reference.md', 'installation', ''],
            };
            $shown = substr($path, strlen($base));
            $operations[] = [
                'page' => $page,
                'section' => $section,
                'heading' => strtoupper($method) . ' ' . ($shown === '' ? '/' : $shown),
                'path' => $path,
                'method' => $method,
                'op' => $op,
                'parameters' => apiParameters($api, $item['parameters'] ?? [], $op['parameters'] ?? []),
            ];
        }
    }

    return $operations;
}

/**
 * Whether an operation asks a customer's bearer token: its security names one, and no requirement of it asks nothing
 * (`{}` — a token optional: anyone's, the customer's when one comes).
 *
 * @param array<string, mixed> $op
 */
function apiSignedIn(array $op): bool
{
    return isset($op['security']) && !in_array([], $op['security'], true);
}

/**
 * An operation's parameters — its path's, and its own in their place where it names one of theirs again —, a reference
 * resolved to the description's own, which keeps its name (`component`).
 *
 * @param array<string, mixed> $api
 * @param list<array<string, mixed>> $path
 * @param list<array<string, mixed>> $own
 * @return list<array<string, mixed>>
 */
function apiParameters(array $api, array $path, array $own): array
{
    $parameters = [];
    foreach ([...$path, ...$own] as $parameter) {
        if (isset($parameter['$ref'])) {
            $component = basename($parameter['$ref']);
            $parameter = ['component' => $component] + $api['components']['parameters'][$component];
        }
        $parameters[$parameter['in'] . ' ' . $parameter['name']] = $parameter;
    }

    return array_values($parameters);
}

/**
 * The parameters the description names `$components`, as a table: what an intro tells once for every operation of a page.
 *
 * @param array<string, mixed> $api
 * @param list<string> $components
 * @return list<string>
 */
function apiParameterTable(array $api, array $components): array
{
    $rows = ['| Parameter | In | Type | Required | What it is |', '|---|---|---|---|---|'];
    foreach ($components as $component) {
        $rows[] = apiParameterRow($api['components']['parameters'][$component], static fn(string $name): string => '`' . $name . '`');
    }

    return $rows;
}

/**
 * @param array<string, mixed> $parameter
 * @param \Closure(string): string $link
 */
function apiParameterRow(array $parameter, \Closure $link): string
{
    return '| `' . $parameter['name'] . '` | ' . $parameter['in'] . ' | ' . cell(apiType($parameter['schema'] ?? [], $link)) . ' | '
        . (($parameter['required'] ?? false) === true ? 'yes' : 'no') . ' | ' . cell(apiText($parameter['description'] ?? '')) . ' |';
}

/**
 * How an operation is documented: its heading, its summary, who may call it (and where else it is), its parameters but the ones
 * its page's intro tells, its body field by field, and its answers.
 *
 * @param array<string, mixed> $api
 * @param array{page: string, section: string, heading: string, path: string, method: string, op: array<string, mixed>, parameters: list<array<string, mixed>>} $operation
 * @param \Closure(string): string $link
 * @param array<string, true> $inlined
 * @return list<string>
 */
function apiOperation(array $api, array $operation, \Closure $link, array $inlined, string $shared): array
{
    $op = $operation['op'];
    $lines = ['### ' . $operation['heading'], '', apiText($op['summary'] ?? '')];

    // Who may call it, and where else it is: an operation of the panels the shop's admins have too, and theirs.
    $facts = [];
    $grant = $op[ApiDescription::MARKER] ?? null;
    $grants = ($operation['page'] === 'Store-Admin-API-Reference.md' ? '' : 'Store-Admin-API-Reference.md') . '#grants';
    $needs = match (true) {
        is_string($grant) => ', when the website grants `' . $grant . '` ([grants](' . $grants . ')) and the sign-in is at most 15 minutes old',
        ($op[ApiDescription::RECENT] ?? false) === true => ', when the sign-in is at most 15 minutes old',
        default => '',
    };
    $who = [
        'public' => isset($op['security']) ? 'anyone; with a bearer token, the signed-in customer ([the customer scheme](#the-customer-scheme)).' : 'anyone.',
        'customer' => 'the signed-in customer ([the customer scheme](#the-customer-scheme)).',
        'admin' => 'an admin of the shop, signed in on its website' . $needs . '.',
    ][$operation['section']] ?? null;
    if ($who !== null) {
        $facts[] = '- **Who:** ' . $who;
    }
    // An operation only one door of the Store API has: under the other's key it is no route at all.
    $door = [
        'website' => 'the website\'s only: under the mini app\'s key it is a `404`.',
        'mini_app' => 'the mini app\'s only: under a website\'s key it is a `404`.',
    ][$op['x-door'] ?? ''] ?? null;
    if ($door !== null) {
        $facts[] = '- **Door:** ' . $door;
    }
    if ($operation['section'] === 'admin') {
        $heading = strtoupper($operation['method']) . ' ' . ApiDescription::PANELS . substr($operation['path'], strlen(ApiDescription::STAFF));
        $facts[] = '- **In the panels:** [`' . $heading . '`](Panels-API-Reference.md#' . githubSlug($heading) . ').';
    } elseif ($grant !== null) {
        $heading = strtoupper($operation['method']) . ' ' . substr($operation['path'], strlen(ApiDescription::PANELS));
        $facts[] = '- **On the website:** the website\'s admins can also use it, as [`' . $heading . '`](Store-Admin-API-Reference.md#' . githubSlug($heading) . ')' . $needs . '.';
    }
    if (isset($op['x-captcha'])) {
        $facts[] = '- **Captcha:** the website\'s captcha, for the action `' . $op['x-captcha'] . '`: send the widget\'s token in `captcha` ([the captcha](Store-API-Sign-In.md#the-captcha)).';
    }
    if ($facts !== []) {
        $lines = [...$lines, '', ...$facts];
    }

    // The parameters every operation of its page takes are its intro's.
    $common = ['Store-API-Reference.md' => ['Store'], 'Store-Admin-API-Reference.md' => ['Store'], 'Panels-API-Reference.md' => ['Panel', 'Shop']][$operation['page']];
    $parameters = array_filter($operation['parameters'], static fn(array $parameter): bool => !in_array($parameter['component'] ?? null, $common, true));
    if ($parameters !== []) {
        $lines = [...$lines, '', '**Parameters**', '', '| Name | In | Type | Required | What it is |', '|---|---|---|---|---|'];
        foreach ($parameters as $parameter) {
            $lines[] = apiParameterRow($parameter, $link);
        }
    }

    if (($op['x-no-body'] ?? false) === true) {
        $lines = [...$lines, '', '**Body:** none.'];
    }
    foreach ($op['requestBody']['content'] ?? [] as $type => $media) {
        $as = ['application/json' => 'JSON', 'multipart/form-data' => 'a form (`multipart/form-data`)'][$type] ?? '`' . $type . '`';
        $lines = [...$lines, '', '**Body**, as ' . $as . ':', '', ...apiShape($api, $media['schema'], $link, $inlined)];
    }

    $lines = [...$lines, '', '**Answers**', '', '| Status | What it is | Body |', '|---|---|---|'];
    $responses = $op['responses'];
    uksort($responses, static fn(int|string $a, int|string $b): int => [(string) $a === 'default', (string) $a] <=> [(string) $b === 'default', (string) $b]);
    foreach ($responses as $status => $response) {
        if (isset($response['$ref'])) {
            $name = basename($response['$ref']);
            $what = '[' . $name . '](' . $shared . '#' . githubSlug('Response: ' . $name) . ')';
            $response = $api['components']['responses'][$name];
        } else {
            $what = cell(apiText($response['description'] ?? ''));
        }
        $lines[] = '| ' . ((string) $status === 'default' ? 'any other' : '`' . $status . '`') . ' | ' . $what . ' | ' . cell(apiContent($response, $link)) . ' |';
    }

    return $lines;
}

/**
 * The schemas `$names` under the page's «Schemas» heading, in the order of their names: each its description and its shape.
 *
 * @param array<string, mixed> $api
 * @param list<string> $names
 * @param \Closure(string): string $link
 * @param array<string, true> $inlined
 * @return list<string>
 */
function apiSchemaSections(array $api, array $names, \Closure $link, array $inlined): array
{
    if ($names === []) {
        return [];
    }
    $lines = ['', '## Schemas'];
    foreach ($names as $name) {
        $schema = $api['components']['schemas'][$name];
        $lines = [...$lines, '', '### ' . $name, ''];
        if (isset($schema['description'])) {
            $lines = [...$lines, apiText($schema['description']), ''];
        }
        $lines = [...$lines, ...apiShape($api, $schema, $link, $inlined, false)];
    }

    return $lines;
}

/**
 * How these pages document a shape: an object's fields as a table (an inner object's under its field's name), an enum's
 * values, or each shape of a choice (a request body inline where it is sent, a shape documented elsewhere as a link);
 * anything else as its type in one line.
 *
 * @param array<string, mixed> $api
 * @param array<string, mixed> $schema
 * @param \Closure(string): string $link
 * @param array<string, true> $inlined
 * @return list<string>
 */
function apiShape(array $api, array $schema, \Closure $link, array $inlined, bool $describe = true): array
{
    if (isset($schema['$ref'])) {
        $name = basename($schema['$ref']);
        if (!isset($inlined[$name])) {
            return [ucfirst(apiType($schema, $link)) . '.'];
        }
        $schema = $api['components']['schemas'][$name];
        $lines = $describe && isset($schema['description']) ? [apiText($schema['description']), ''] : [];

        return [...$lines, ...apiShape($api, $schema, $link, $inlined, false)];
    }
    if (isset($schema['oneOf'])) {
        $lines = ['One of:'];
        foreach ($schema['oneOf'] as $choice) {
            $name = isset($choice['$ref']) ? basename($choice['$ref']) : null;
            if ($name !== null && isset($inlined[$name])) {
                $lines = [...$lines, '', '**`' . $name . '`**' . (isset($api['components']['schemas'][$name]['description']) ? ' — ' . apiText($api['components']['schemas'][$name]['description']) : ''), '', ...apiShape($api, $api['components']['schemas'][$name], $link, $inlined, false)];
            } else {
                $lines[] = '- ' . apiType($choice, $link);
            }
        }

        return $lines;
    }
    if (isset($schema['properties'])) {
        return ['| Field | Type | Required | What it is |', '|---|---|---|---|', ...apiFieldRows($schema, '', $link)];
    }

    return [ucfirst(apiType($schema, $link)) . '.'];
}

/**
 * An object's fields as rows of its table — an inner object's, or a list of them, under the field's name (`name.field`,
 * `name[].field`).
 *
 * @param array<string, mixed> $schema
 * @param \Closure(string): string $link
 * @return list<string>
 */
function apiFieldRows(array $schema, string $prefix, \Closure $link): array
{
    $rows = [];
    $required = $schema['required'] ?? [];
    foreach ($schema['properties'] ?? [] as $name => $property) {
        $rows[] = '| `' . $prefix . $name . '` | ' . cell(apiType($property, $link)) . ' | ' . (in_array($name, $required, true) ? 'yes' : 'no') . ' | ' . cell(apiText($property['description'] ?? '')) . ' |';
        if (isset($property['properties'])) {
            $rows = [...$rows, ...apiFieldRows($property, $prefix . $name . '.', $link)];
        } elseif (isset($property['items']['properties'])) {
            $rows = [...$rows, ...apiFieldRows($property['items'], $prefix . $name . '[].', $link)];
        }
    }

    return $rows;
}

/**
 * A schema's type in a few words — a shape documented elsewhere as a link to it, a list of what, an enum's values, a string's
 * format and pattern, the bounds of a number, a text's length or a list —, `or null` where it may be.
 *
 * @param array<string, mixed> $schema
 * @param \Closure(string): string $link
 */
function apiType(array $schema, \Closure $link): string
{
    $words = match (true) {
        isset($schema['$ref']) => $link(basename($schema['$ref'])),
        isset($schema['allOf']) => implode(' and ', array_map(static fn(array $part): string => apiType($part, $link), $schema['allOf'])),
        isset($schema['oneOf']) => implode(' or ', array_map(static fn(array $choice): string => apiType($choice, $link), $schema['oneOf'])),
        ($schema['type'] ?? null) === 'array' => 'list of ' . apiType($schema['items'] ?? [], $link),
        ($schema['type'] ?? null) === 'object' && !isset($schema['properties']) && is_array($schema['additionalProperties'] ?? null) => 'map of ' . apiType($schema['additionalProperties'], $link),
        ($schema['format'] ?? null) === 'binary' => 'file',
        default => (string) ($schema['type'] ?? 'any value'),
    };
    if (isset($schema['format']) && $schema['format'] !== 'binary') {
        $words .= ' (' . $schema['format'] . ')';
    }
    if (isset($schema['enum'])) {
        $words .= ': ' . implode(', ', array_map(static fn(mixed $value): string => '`' . (is_string($value) ? $value : json_encode($value)) . '`', $schema['enum']));
    }
    if (isset($schema['pattern'])) {
        $words .= ' matching `' . $schema['pattern'] . '`';
    }
    foreach (['minimum' => ', at least ', 'maximum' => ', at most ', 'minLength' => ', length at least ', 'maxLength' => ', length at most ', 'minItems' => ', at least ', 'maxItems' => ', at most '] as $bound => $says) {
        if (isset($schema[$bound])) {
            $words .= $says . $schema[$bound];
        }
    }

    return $words . (($schema['nullable'] ?? false) === true ? ' or null' : '');
}

/**
 * What an answer carries: a shape (JSON), the bytes of a file of its media types, or nothing.
 *
 * @param array<string, mixed> $response
 * @param \Closure(string): string $link
 */
function apiContent(array $response, \Closure $link): string
{
    $json = [];
    $bytes = [];
    foreach ($response['content'] ?? [] as $type => $media) {
        if ($type === 'application/json') {
            $json[] = apiType($media['schema'], $link);
        } else {
            $bytes[] = '`' . $type . '`';
        }
    }

    return implode('; ', [...$json, ...($bytes === [] ? [] : ['the bytes, as ' . implode(', ', $bytes)])]) ?: 'none';
}

/**
 * How a page names a shape: a link to where it is documented — on this page, on another, or on the shared page.
 *
 * @param array<string, string> $homes Each shape's page
 * @return \Closure(string): string
 */
function apiLink(array $homes, string $page): \Closure
{
    return static function (string $name) use ($homes, $page): string {
        $home = $homes[$name] ?? null;
        if ($home === null) {
            return '`' . $name . '`';
        }

        return '[' . $name . '](' . ($home === $page ? '' : $home) . '#' . githubSlug($name) . ')';
    };
}

/**
 * The shapes a request's body alone uses — documented at the operation that takes it, field by field, never under «Schemas»:
 * one no other shape, answer or parameter names, or a choice of such a body.
 *
 * @param array<string, mixed> $api
 * @return array<string, true>
 */
function inlinedSchemas(array $api): array
{
    $bodies = [];
    $named = [...schemaRefs($api['components']['responses']), ...schemaRefs($api['components']['parameters'])];
    foreach ($api['paths'] as $item) {
        foreach ($item as $op) {
            if (!is_array($op)) {
                continue;
            }
            foreach ($op['requestBody']['content'] ?? [] as $media) {
                if (isset($media['schema']['$ref'])) {
                    $bodies[basename($media['schema']['$ref'])] = true;
                } else {
                    $named = [...$named, ...schemaRefs($media['schema'] ?? [])];
                }
            }
            unset($op['requestBody']);
            $named = [...$named, ...schemaRefs($op)];
        }
    }
    $choices = [];
    foreach ($api['components']['schemas'] as $name => $schema) {
        foreach ($schema['oneOf'] ?? [] as $choice) {
            if (isset($choice['$ref'])) {
                $choices[basename($choice['$ref'])][] = $name;
            }
        }
        unset($schema['oneOf']);
        $named = [...$named, ...schemaRefs($schema)];
    }
    $named = array_fill_keys($named, true);

    // A body, or a choice of one, that nothing else names.
    $inlined = array_diff_key($bodies + array_fill_keys(array_keys($choices), true), $named);
    do {
        $before = count($inlined);
        foreach (array_keys($inlined) as $name) {
            if (!isset($bodies[$name]) && array_diff($choices[$name] ?? [], array_keys($inlined)) !== []) {
                unset($inlined[$name]);
            }
        }
    } while (count($inlined) !== $before);

    return $inlined;
}

/**
 * The shapes an operation reaches — its parameters' (its path's too), its body's, its answers' (the description's own
 * answers too), and every shape they name in turn —, but the bodies documented where they are sent.
 *
 * @param array<string, mixed> $api
 * @param array{op: array<string, mixed>, parameters: list<array<string, mixed>>} $operation
 * @param array<string, true> $inlined
 * @return list<string>
 */
function schemasReached(array $api, array $operation, array $inlined): array
{
    $responses = [];
    foreach ($operation['op']['responses'] ?? [] as $response) {
        $responses[] = isset($response['$ref']) ? $api['components']['responses'][basename($response['$ref'])] : $response;
    }
    $seen = [];
    $queue = schemaRefs([$operation['parameters'], $operation['op']['requestBody'] ?? [], $responses]);
    while ($queue !== []) {
        $name = array_shift($queue);
        if (isset($seen[$name])) {
            continue;
        }
        $seen[$name] = true;
        $queue = [...$queue, ...schemaRefs($api['components']['schemas'][$name] ?? fail("resources/api/openapi.yaml names a shape it does not describe: {$name}."))];
    }

    return array_values(array_filter(array_keys($seen), static fn(string $name): bool => !isset($inlined[$name])));
}

/**
 * The names of the shapes a part of the description names (`#/components/schemas/…`), however deep.
 *
 * @return list<string>
 */
function schemaRefs(mixed $node): array
{
    if (!is_array($node)) {
        return [];
    }
    $names = [];
    foreach ($node as $key => $value) {
        if ($key === '$ref' && is_string($value) && str_starts_with($value, '#/components/schemas/')) {
            $names[] = basename($value);
        } else {
            $names = [...$names, ...schemaRefs($value)];
        }
    }

    return $names;
}

/** The start of an operation's summary, for the operations table: up to the first colon, dash, semicolon or sentence end. */
function apiGist(string $summary): string
{
    $summary = (string) preg_replace('/\s+/', ' ', trim($summary));
    $cut = preg_split('/(?::\s|\s—\s|;\s|\.\s)/u', $summary, 2);

    return rtrim($cut[0] ?? $summary, '.');
}

/**
 * A description as Markdown text: on one line, with `<` and `>` outside code spans written as entities (otherwise a page
 * would take `<token>` for an HTML tag and drop it).
 */
function apiText(string $text): string
{
    $parts = preg_split('/(`[^`]*`)/', (string) preg_replace('/\s+/u', ' ', trim($text)), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    foreach ($parts as $index => $part) {
        if ($index % 2 === 0) {
            $parts[$index] = str_replace(['<', '>'], ['&lt;', '&gt;'], $part);
        }
    }

    return implode('', $parts);
}

/** The comment a generated page starts with: what it is made from, and how to make it again. */
function generatedNotice(string $source): string
{
    return "<!-- Generated by scripts/docs.php from {$source}. Do not edit it: change the code, then run `php scripts/docs.php`. -->\n";
}

/**
 * The registry of drivers the container keeps under `$id`.
 *
 * @return Registry<Driver>
 */
function registry(Container $container, string $id): Registry
{
    $registry = $container->get($id);
    if (!$registry instanceof Registry) {
        fail("The container's {$id} is no driver registry.");
    }

    return $registry;
}

/** A value as config.php writes it. */
function phpValue(mixed $value): string
{
    return match (true) {
        $value === null => 'null',
        is_bool($value) => $value ? 'true' : 'false',
        default => var_export($value, true),
    };
}

/** Text that goes in a table's cell: on one line, its bars escaped. */
function cell(string $text): string
{
    return str_replace(['|', "\r\n", "\n"], ['\|', ' ↵ ', ' ↵ '], $text);
}

/** @return list<string> The generated pages that are not as the code makes them now */
function stalePages(string $root, string $docs): array
{
    $problems = [];
    foreach (generatedPages($root) as $name => $markdown) {
        if (readPage($docs . '/' . $name) !== $markdown) {
            $problems[] = "docs/{$name} is not as the code makes it now: run `php scripts/docs.php`.";
        }
    }

    return $problems;
}

/**
 * The @names of the release notes outside code: docs/Releases.md is each release's text on GitHub, where a bare @name
 * links that GitHub account, notifies it and lists it among the release's contributors.
 *
 * @return list<string>
 */
function mentionProblems(string $docs): array
{
    $problems = [];
    foreach (proseLines(readPage($docs . '/Releases.md')) as $line => $text) {
        outsideCode($text, static function (string $prose) use (&$problems, $line): string {
            preg_match_all('/(?<![\w\/.@])@[A-Za-z0-9](?:-?[A-Za-z0-9])*/u', $prose, $mentions);
            foreach ($mentions[0] as $mention) {
                $problems[] = "docs/Releases.md:{$line}: {$mention} in a release's text on GitHub mentions that GitHub account and lists it among the release's contributors: write it as code, in backticks.";
            }

            return $prose;
        });
    }

    return $problems;
}

// --- the links -------------------------------------------------------------------------------------------------------

/**
 * What is wrong with the tree's pages and links: a page whose name is not of the tree's form, or that its language's
 * sidebar does not list; a language's sidebar out of the English one's order; an English heading GitHub and Docsify
 * would give two anchors; a link between pages to a page or a heading that is not there, to another language's page
 * that is neither the same page nor a generated reference, or one that leaves the tree (the wiki and Pages have nothing
 * but docs/); and the links of the repository's front page (README.md) to its files.
 *
 * @return list<string>
 */
function linkProblems(string $root, string $docs): array
{
    $problems = [];
    $pages = pages($docs);
    $anchors = [];
    $folded = [];
    foreach ($pages as $page => $markdown) {
        if (preg_match('/^(_Sidebar|_Footer|[A-Z][A-Za-z0-9]*(-[A-Za-z0-9]+)*)\.md\z/', basename($page)) !== 1) {
            $problems[] = "docs/{$page}: a page's name is Title-Case-With-Dashes.md (the wiki has one namespace, and Docsify a route a page).";
        }
        if (isset($folded[strtolower($page)])) {
            $problems[] = "docs/{$page}: another page has this name in another case ({$folded[strtolower($page)]}).";
        }
        $folded[strtolower($page)] = $page;
        $anchors[$page] = [];
        foreach (headings($markdown) as [$line, $text]) {
            $github = githubSlug($text);
            // Docsify gives a language's headings GitHub's anchors (docs/index.html); English's keep to the one both make.
            $docsify = docsifySlug($text);
            if (languageOf($page) === '' && $github !== $docsify) {
                $problems[] = "docs/{$page}:{$line}: the heading \"{$text}\" is #{$github} on GitHub but #{$docsify} in Docsify: leave out what one drops and the other keeps (a dash or a slash between spaces, a leading digit, «»).";
            }
            $anchors[$page][] = $github;
        }
        $anchors[$page] = numbered($anchors[$page]);
    }

    // Each language's sidebar: the pages it lists, in its order.
    $listed = [];
    foreach ($pages as $page => $markdown) {
        foreach (links($markdown) as [$line, $target]) {
            if (isExternal($target)) {
                continue;
            }
            $link = resolveLink($page, $target);
            if ($link === null) {
                $problems[] = "docs/{$page}:{$line}: ({$target}) leaves the tree — a page links to a page of its language as Page-Name.md, to its English version or a generated reference as ../Page-Name.md (from a language's folder), and to anything else by its full https:// address.";

                continue;
            }
            [$to, $anchor] = $link;
            if (basename($page) === '_Sidebar.md') {
                $listed[languageOf($page)][$to] = true;
            }
            $problem = targetProblem($anchors, $to, $anchor) ?? crossingProblem($pages, $page, $to);
            if ($problem !== null) {
                $problems[] = "docs/{$page}:{$line}: ({$target}) {$problem}";
            }
        }
    }
    foreach (array_keys($pages) as $page) {
        $language = languageOf($page);
        if (!str_starts_with(basename($page), '_') && !isset($listed[$language][$page])) {
            $problems[] = "docs/{$page}: " . folderOf($language) . "_Sidebar.md does not list it — every page is in its language's navigation.";
        }
    }
    // A language's sidebar is the English one's, as far as it goes: the pages it lists in the same order.
    $english = array_values(array_unique(array_map('basename', array_keys($listed[''] ?? []))));
    foreach (array_keys(LANGUAGES) as $code) {
        $own = array_values(array_unique(array_map('basename', array_keys($listed[$code] ?? []))));
        $order = array_values(array_intersect($english, $own));
        if ($own !== $order) {
            $problems[] = "docs/{$code}/_Sidebar.md: its pages are not in _Sidebar.md's order, which lists them " . implode(', ', $order) . '.';
        }
    }

    // The repository's front page links to its files, to the tree's pages (docs/Page-Name.md#anchor, a language's
    // docs/fa/Page-Name.md) and to itself.
    $file = 'README.md';
    $markdown = readPage($root . '/' . $file);
    $anchors[$file] = numbered(array_map(static fn(array $heading): string => githubSlug($heading[1]), headings($markdown)));
    foreach (links($markdown) as [$line, $target]) {
        if (isExternal($target)) {
            continue;
        }
        [$path, $anchor] = array_pad(explode('#', $target, 2), 2, null);
        $page = $path === '' ? $file : (preg_match('#^docs/((?:[a-z]{2,3}(?:-[a-z0-9]+)?/)?[^/]+\.md)\z#', $path, $match) === 1 ? $match[1] : null);
        if ($page !== null) {
            $problem = targetProblem($anchors, $page, $anchor);
            if ($problem !== null) {
                $problems[] = "{$file}:{$line}: ({$target}) {$problem}";
            }
        } elseif (!file_exists($root . '/' . $path)) {
            $problems[] = "{$file}:{$line}: ({$target}) is no file of the repository.";
        }
    }

    return $problems;
}

/**
 * Why a link to `$page` (and its heading `$anchor`) leads nowhere; null when it leads somewhere.
 *
 * @param array<string, list<string>> $anchors Each page's anchors
 */
function targetProblem(array $anchors, string $page, ?string $anchor): ?string
{
    if (!isset($anchors[$page])) {
        return 'is no page of docs/.';
    }
    if ($anchor !== null && !in_array($anchor, $anchors[$page], true)) {
        return "names no heading of {$page} (its anchors: " . implode(', ', $anchors[$page]) . ').';
    }

    return null;
}

/**
 * Where a link of the page `$from` leads, as a page's path under docs/ and the heading's anchor it names (null for
 * none); null for a link the tree does not write. A page links to its language's pages as `Page-Name.md`, to a heading
 * of its own as `#anchor`; an English page to its version in a language as `fa/Page-Name.md`, a language's page to
 * English's as `../Page-Name.md` and to another language's as `../de/Page-Name.md`.
 *
 * @return array{0: string, 1: ?string}|null
 */
function resolveLink(string $from, string $target): ?array
{
    if ($target === '' || preg_match('~^(?:(\.\./)?([a-z]{2,3}(?:-[a-z0-9]+)?/)?([A-Za-z0-9-]+\.md))?(?:#(.*))?\z~', $target, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
        return null;
    }
    $up = $match[1] ?? null;
    $language = $match[2] ?? null;
    $name = $match[3] ?? null;
    $anchor = $match[4] ?? null;
    if ($name === null) {
        return [$from, $anchor];
    }
    $folder = folderOf(languageOf($from));
    if ($up !== null) {
        // Up from a language's folder to English's, which is the top of the tree.
        if ($folder === '') {
            return null;
        }
        $folder = '';
    } elseif ($language !== null && $folder !== '') {
        return null;
    }

    return [$folder . ($language ?? '') . $name, $anchor];
}

/**
 * Why a link from the page `$from` to `$to`, a page of another language, should not be there; null when it may be: a
 * page links to its own language's pages, to its own version in another language (the line atop it), and a language's
 * page to the generated references, which are English only.
 *
 * @param array<string, string> $pages
 */
function crossingProblem(array $pages, string $from, string $to): ?string
{
    $page = basename($from);
    if (languageOf($from) === languageOf($to) || (basename($to) === $page && !str_starts_with($page, '_'))) {
        return null;
    }
    if (languageOf($to) === '' && isGenerated($pages[$to] ?? '')) {
        return null;
    }

    return 'is another language\'s page: a page links to its own language\'s pages, to its own version in another language, and (from a language\'s folder) to the generated references, which are English only.';
}

function isExternal(string $target): bool
{
    return preg_match('#^(https?:|mailto:)#', $target) === 1;
}

/**
 * Every page of the tree, by its path under docs/: English's (Page-Name.md), then each language's in its folder
 * (fa/Page-Name.md).
 *
 * @return array<string, string>
 */
function pages(string $docs): array
{
    $pages = [];
    foreach (['', ...array_keys(LANGUAGES)] as $code) {
        $folder = folderOf($code);
        $here = [];
        foreach (Files::in(rtrim($docs . '/' . $folder, '/'), '.md') as $file) {
            $here[$folder . basename($file)] = readPage($file);
        }
        ksort($here);
        $pages += $here;
    }

    return $pages;
}

/** A page as Markdown, its line breaks LF whatever the checkout did to them; nothing for a page that is not there. */
function readPage(string $file): string
{
    return is_file($file) ? str_replace("\r\n", "\n", (string) file_get_contents($file)) : '';
}

/**
 * The headings of a page (outside its code), each with its line and its text as the reader sees it.
 *
 * @return list<array{0: int, 1: string}>
 */
function headings(string $markdown): array
{
    $headings = [];
    foreach (proseLines($markdown) as $number => $line) {
        if (preg_match('/^ {0,3}#{1,6}[ \t]+(.+?)[ \t]*#*[ \t]*\z/', $line, $match) === 1) {
            // What the reader sees of the heading: a link's words, code without its backticks, no emphasis marks, and
            // outside code no tags (<code dir="ltr">), its entities (&rlm;) as their characters.
            $text = outsideCode((string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $match[1]), static fn(string $prose): string => html_entity_decode(strip_tags($prose), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $headings[] = [$number, str_replace(['`', '*'], '', $text)];
        }
    }

    return $headings;
}

/**
 * The anchors of a page's headings in order, a second of one name numbered as GitHub and Docsify both number it (-1, -2).
 *
 * @param list<string> $slugs
 * @return list<string>
 */
function numbered(array $slugs): array
{
    $seen = [];
    $anchors = [];
    foreach ($slugs as $slug) {
        $anchors[] = isset($seen[$slug]) ? $slug . '-' . $seen[$slug] : $slug;
        $seen[$slug] = ($seen[$slug] ?? 0) + 1;
    }

    return $anchors;
}

/**
 * A heading's anchor as GitHub makes it: lower case, every mark but letters, digits, _ and - dropped, each space a dash.
 * The zero-width non-joiner Persian writes inside words (می‌شود) and the joiner stay, as GitHub keeps them; the right-to-left
 * mark, «», ؟ and ، go.
 */
function githubSlug(string $text): string
{
    return str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc}\x{200C}\x{200D} -]/u', '', mb_strtolower($text)));
}

/**
 * The text with `$prose` done to all of it but its code spans, which stay as they are.
 *
 * @param \Closure(string): string $prose
 */
function outsideCode(string $text, \Closure $prose): string
{
    $spans = [];
    $masked = (string) preg_replace_callback('/(`+)(?:(?!\1).)+?\1/u', static function (array $match) use (&$spans): string {
        $spans[] = $match[0];

        return "\u{E000}" . (count($spans) - 1) . "\u{E000}";
    }, $text);

    return (string) preg_replace_callback('/\x{E000}(\d+)\x{E000}/u', static fn(array $match): string => $spans[(int) $match[1]], $prose($masked));
}

/** A heading's anchor as Docsify makes it (its slugify): Latin letters lowered, its marks dropped, spaces and dash runs one dash. */
function docsifySlug(string $text): string
{
    $slug = (string) preg_replace_callback('/[A-Z]+/', static fn(array $match): string => strtolower($match[0]), trim($text));
    $slug = (string) preg_replace('/[\x{2000}-\x{206F}\x{2E00}-\x{2E7F}\\\\\'!"#$%&()*+,.\/:;<=>?@\[\]^`{|}~]/u', '', $slug);
    $slug = (string) preg_replace('/-+/', '-', (string) preg_replace('/\s/u', '-', $slug));

    return (string) preg_replace('/^(\d)/', '_$1', $slug);
}

/**
 * Every link of a page — `[words](target)`, an image's too — outside its code, with its line.
 *
 * @return list<array{0: int, 1: string}>
 */
function links(string $markdown): array
{
    $links = [];
    mapLinks($markdown, static function (string $target, int $line) use (&$links): string {
        $links[] = [$line, $target];

        return $target;
    });

    return $links;
}

/**
 * The page with every link outside its code — a fence, a code span — given the target `$link` answers for it.
 *
 * @param \Closure(string, int): string $link The target, and its line
 */
function mapLinks(string $markdown, \Closure $link): string
{
    $lines = explode("\n", $markdown);
    foreach (proseLines($markdown) as $number => $line) {
        $lines[$number - 1] = (string) preg_replace_callback(
            '/(`+)(?:(?!\1).)+?\1|\]\(([^)\s]+)((?:\s+"[^"]*")?)\)/',
            static fn(array $match): string => ($match[2] ?? '') === '' ? $match[0] : '](' . $link($match[2], $number) . ($match[3] ?? '') . ')',
            $line,
        );
    }

    return implode("\n", $lines);
}

/**
 * The lines of a page that are prose — not a fenced block of code —, by their number.
 *
 * @return array<int, string>
 */
function proseLines(string $markdown): array
{
    $prose = [];
    $fence = null;
    foreach (explode("\n", $markdown) as $index => $line) {
        if (fenceEdge($line, $fence) === null && $fence === null) {
            $prose[$index + 1] = $line;
        }
    }

    return $prose;
}

/**
 * Follows a page's fenced blocks of code line by line: 'opens' or 'closes' for the line that starts or ends one, null for
 * any other. `$fence` is kept between the calls: the marks of the block the line is in, null outside one.
 */
function fenceEdge(string $line, ?string &$fence): ?string
{
    if ($fence === null) {
        if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $match) !== 1) {
            return null;
        }
        $fence = $match[1];

        return 'opens';
    }
    // Closed by as many of its marks, or more, and nothing after them.
    if (preg_match('/^ {0,3}(`{3,}|~{3,})[ \t]*\z/', $line, $match) !== 1 || $match[1][0] !== $fence[0] || strlen($match[1]) < strlen($fence)) {
        return null;
    }
    $fence = null;

    return 'closes';
}

// --- the languages ---------------------------------------------------------------------------------------------------

/** The language of a page by its path under docs/: its folder's code, '' for English's at the top. */
function languageOf(string $page): string
{
    return str_contains($page, '/') ? (string) strstr($page, '/', true) : '';
}

/** A language's direction by its code, 'ltr' or 'rtl' — English's ('') left to right. */
function directionOf(string $code): string
{
    return LANGUAGES[$code]['dir'] ?? 'ltr';
}

/** A language's folder under docs/: `fa/`, '' for English. */
function folderOf(string $code): string
{
    return $code === '' ? '' : $code . '/';
}

/** Whether a page is one scripts/docs.php writes (its notice atop it): those are English only. */
function isGenerated(string $markdown): bool
{
    return str_starts_with($markdown, '<!-- Generated by scripts/docs.php ');
}

/**
 * The line a page starts with that links its versions in the other languages — `[فارسی](fa/Page-Name.md)` atop an
 * English page, `[English](../Page-Name.md)` atop a Persian one, more joined by ` · `, English first, then LANGUAGES'
 * order —; null for a page no other language has, and for the sidebars, the footers and the generated pages.
 *
 * @param array<string, string> $pages
 */
function languageLine(array $pages, string $page): ?string
{
    $name = basename($page);
    if (str_starts_with($name, '_') || isGenerated($pages[$page] ?? '')) {
        return null;
    }
    $from = languageOf($page);
    $links = [];
    foreach (['' => ['name' => ENGLISH]] + LANGUAGES as $code => $language) {
        $other = folderOf((string) $code) . $name;
        if ((string) $code !== $from && isset($pages[$other])) {
            $links[] = '[' . $language['name'] . '](' . ($from === '' ? '' : '../') . $other . ')';
        }
    }

    return $links === [] ? null : implode(' · ', $links);
}

/** The line a page starts with that links its other languages' versions, as it is now: null for a page without one. */
function currentLanguageLine(string $markdown): ?string
{
    $lines = explode("\n", $markdown, 3);

    return count($lines) > 1 && $lines[1] === '' && preg_match('/^\[[^\]]+\]\([^)\s]+\)(?: · \[[^\]]+\]\([^)\s]+\))*\z/u', $lines[0]) === 1 ? $lines[0] : null;
}

/** A page without the line to its other languages and the blank line after it. */
function withoutLanguageLine(string $markdown): string
{
    $line = currentLanguageLine($markdown);

    return $line === null ? $markdown : substr($markdown, strlen($line) + 2);
}

/**
 * The pages whose line to their other languages is not the one they should start with, by their path under docs/,
 * each as it should be: that line written (or taken out), the rest as it is.
 *
 * @param array<string, string> $pages
 * @return array<string, string>
 */
function languageLineFixes(array $pages): array
{
    $fixes = [];
    foreach ($pages as $page => $markdown) {
        $line = languageLine($pages, $page);
        if (currentLanguageLine($markdown) !== $line) {
            $fixes[$page] = ($line === null ? '' : $line . "\n\n") . withoutLanguageLine($markdown);
        }
    }

    return $fixes;
}

/**
 * What is wrong with the languages, and the notes on them: a folder of docs/ with pages that is no language, a language
 * without its front page, sidebar or footer, docs/index.html's languages not these; a translated page without its
 * English page, or of a generated one; a page whose line to its other languages is not the one it should start with; on
 * a right-to-left page, what keeps it from reading right to left (rtlProblems()); and the pages English has that a
 * language does not have yet — a note, or with `$requireTranslations` a problem each.
 *
 * @return array{0: list<string>, 1: list<string>} The problems, and the notes
 */
function languageProblems(string $docs, bool $requireTranslations): array
{
    $problems = [];
    $notes = [];
    $pages = pages($docs);

    foreach (Files::in($docs, folders: true) as $folder) {
        $code = basename($folder);
        if (!isset(LANGUAGES[$code]) && Files::in($folder, '.md') !== []) {
            $problems[] = "docs/{$code}/ has pages but is no language: a language is added to LANGUAGES in scripts/docs.php and to the languages of docs/index.html.";
        }
    }
    foreach (array_keys(LANGUAGES) as $code) {
        foreach (['Home.md', '_Sidebar.md', '_Footer.md'] as $name) {
            if (!isset($pages[$code . '/' . $name])) {
                $problems[] = "docs/{$code}/{$name} is not there: every language has its front page, its sidebar and its footer.";
            }
        }
    }

    // Docsify's languages, which docs/index.html lists as `{ path: '/fa/', name: 'فارسی', dir: 'rtl', … }`.
    preg_match_all("~\\{ path: '/([a-z0-9-]+)/', name: '([^']+)', dir: '(ltr|rtl)'~u", readPage($docs . '/index.html'), $entries, PREG_SET_ORDER);
    $site = [];
    foreach ($entries as $entry) {
        $site[$entry[1]] = ['name' => $entry[2], 'dir' => $entry[3]];
    }
    if ($site !== LANGUAGES) {
        $problems[] = 'docs/index.html lists the languages ' . (json_encode($site, JSON_UNESCAPED_UNICODE) ?: '?') . ', and LANGUAGES in scripts/docs.php ' . (json_encode(LANGUAGES, JSON_UNESCAPED_UNICODE) ?: '?') . ': the two list the same, in the same order.';
    }

    foreach ($pages as $page => $markdown) {
        $code = languageOf($page);
        $name = basename($page);
        if ($code !== '' && !str_starts_with($name, '_')) {
            if (!isset($pages[$name])) {
                $problems[] = "docs/{$page} translates no page: docs/{$name} is not there, and a language's page has the name of the English page it translates.";
            } elseif (isGenerated($pages[$name])) {
                $problems[] = "docs/{$page}: the generated references are English only — a language's pages link to ../{$name}.";
            }
        }
        $line = languageLine($pages, $page);
        $current = currentLanguageLine($markdown);
        if ($current !== $line) {
            $problems[] = "docs/{$page}: " . ($line === null ? 'it starts with a line to other languages, and none has this page' : "its first line, then a blank one, is the line to its other languages' versions, {$line}") . ': run `php scripts/docs.php`, which writes it.';
        }
        if (directionOf($code) === 'rtl') {
            $problems = [...$problems, ...rtlProblems($page, $markdown, $code)];
        }
    }

    $english = array_keys(array_filter($pages, static fn(string $markdown, string $page): bool => languageOf($page) === '' && !str_starts_with($page, '_') && !isGenerated($markdown), ARRAY_FILTER_USE_BOTH));
    foreach (LANGUAGES as $code => $language) {
        $missing = array_values(array_filter($english, static fn(string $page): bool => !isset($pages[$code . '/' . $page])));
        if ($requireTranslations) {
            foreach ($missing as $page) {
                $problems[] = "docs/{$code}/{$page} is not there: every page but the generated references is translated (--require-translations).";
            }
        } elseif ($missing !== []) {
            $notes[] = sprintf('docs/%s/ (%s) has %d of the %d pages to translate; not yet: %s.', $code, $language['name'], count($english) - count($missing), count($english), implode(', ', $missing));
        }
    }

    return [$problems, $notes];
}

/**
 * What keeps a right-to-left page from reading right to left in all three places: its text not wrapped, after the line
 * to its other languages, in a <div> of its direction and language (the wiki and Docsify set a page's direction by
 * it); a code block that names no language (GitHub's view gives one that names it `dir="auto"`, and one that does not
 * the page's direction); a heading, a paragraph or a list item whose first letter is Latin (GitHub's view gives each
 * `dir="auto"`, its direction its first letter's); and a code span that starts or ends with a mark beside a left-to-right
 * word, which a right-to-left line moves to its other end (`--check` shown as `check--`) — beside a right-to-left word (a
 * Persian message quoted) it stays where the line puts it (movesRightToLeft()).
 *
 * @return list<string>
 */
function rtlProblems(string $page, string $markdown, string $code): array
{
    $problems = [];
    $body = withoutLanguageLine($markdown);
    // The lines the line to its other languages takes, with the blank after it.
    $offset = substr_count(substr($markdown, 0, strlen($markdown) - strlen($body)), "\n");
    $open = '<div dir="rtl" lang="' . $code . '">';
    if (!str_starts_with($body, $open . "\n\n") || !str_ends_with($body, "\n\n</div>\n")) {
        $problems[] = "docs/{$page}: a right-to-left page's text is wrapped — after the line to its other languages — in {$open}, a blank line, the text, a blank line and </div> (docs/Contributing.md, \"Documentation\").";
    }

    $fence = null;
    foreach (explode("\n", $body) as $index => $line) {
        if (fenceEdge($line, $fence) === 'opens' && preg_match('/^ {0,3}(?:`+|~+)[ \t]*\z/', $line) === 1) {
            $problems[] = sprintf('docs/%s:%d: a code block names its language (```bash, ```php, ```text): GitHub shows one that names none right to left on this page.', $page, $index + 1 + $offset);
        }
    }

    // A loose list's text is in paragraphs of their own direction, which `dir="auto"` passes over: GitHub gives the list
    // itself, its bullets, the left-to-right default.
    $listed = false;
    $blank = false;
    $prose = proseLines($body);
    foreach (explode("\n", $body) as $index => $line) {
        // A fenced block is read by its opening line: in an item, it is indented.
        if (!isset($prose[$index + 1]) && preg_match('/^\s*(`{3,}|~{3,})/', $line) !== 1) {
            continue;
        }
        if (trim($line) === '') {
            $blank = $listed;

            continue;
        }
        $item = preg_match('/^\s*(?:[-*+]|\d{1,9}[.)])[ \t]+/', $line) === 1;
        $within = preg_match('/^(?: {2,}|\t)\S/', $line) === 1;
        if ($blank && ($item || $within)) {
            $problems[] = sprintf('docs/%s:%d: a list has no blank line between its items nor within one (a code block in an item follows its text directly): GitHub shows a loose list\'s bullets left to right.', $page, $index + 1 + $offset);
        }
        $listed = $item || ($listed && $within);
        $blank = false;
    }

    foreach (directionBlocks($body) as [$line, $text]) {
        if (firstStrongDirection($text) === 'ltr') {
            $problems[] = sprintf('docs/%s:%d: "%s" starts with a Latin letter, and GitHub sets a heading\'s, a paragraph\'s and a list item\'s direction by its first letter: start it with a word of the page\'s language (where none fits, with &rlm;).', $page, $line + $offset, mb_substr(trim($text), 0, 30));
        }
    }

    foreach (proseLines($body) as $number => $line) {
        preg_match_all('/(`+)((?:(?!\1).)+?)\1/u', $line, $spans, PREG_SET_ORDER);
        foreach ($spans as $span) {
            if (movesRightToLeft($span[2])) {
                $problems[] = sprintf('docs/%s:%d: %s starts or ends with a mark a right-to-left line moves to its other end on GitHub: write it <code dir="ltr">%s</code>.', $page, $number + $offset, $span[0], htmlspecialchars(trim($span[2]), ENT_NOQUOTES));
            }
        }
    }

    return $problems;
}

/**
 * The blocks of a page whose direction GitHub's view takes from their first letter (`dir="auto"`): each heading,
 * paragraph and list item outside code — not a table's cells, nor HTML —, by its first line, its text as it reads.
 *
 * @return list<array{0: int, 1: string}>
 */
function directionBlocks(string $markdown): array
{
    $blocks = [];
    $open = null;
    $last = 0;
    $quoted = false;
    foreach (proseLines($markdown) as $number => $line) {
        // After a fenced block, a block of its own.
        $after = $number !== $last + 1;
        $last = $number;
        $quote = preg_match('/^ {0,3}>/', $line) === 1;
        $line = (string) preg_replace('/^ {0,3}(?:> ?)+/', '', $line);
        // A tag at the start of a line begins HTML of its own — but not a phrasing tag on a wrapped line of the block
        // that is open (a `<code dir="ltr">` the wrap happened to fall before): Markdown reads on with the paragraph.
        $phrase = $open !== null && !$after && $quote === $quoted
            && preg_match('/^\s*<\/?(?:a|abbr|b|bdi|bdo|br|code|em|i|kbd|mark|small|span|strong|sub|sup)\b/i', $line) === 1;
        if (trim($line) === '' || (!$phrase && preg_match('/^\s*(?:<|\||(?:[-*_][ \t]*){3,}\z)/', $line) === 1)) {
            if ($open !== null) {
                $blocks[] = $open;
            }
            $open = null;
            $quoted = $quote;

            continue;
        }
        $heading = preg_match('/^ {0,3}#{1,6}[ \t]+(.*)\z/', $line, $title) === 1;
        $item = preg_match('/^\s*(?:[-*+]|\d{1,9}[.)])[ \t]+(.*)\z/', $line, $words) === 1;
        if ($heading || $item || $after || $open === null || $quote !== $quoted) {
            if ($open !== null) {
                $blocks[] = $open;
            }
            $open = $heading ? null : [$number, $item ? $words[1] : $line];
            if ($heading) {
                $blocks[] = [$number, $title[1]];
            }
        } else {
            $open[1] .= "\n" . $line;
        }
        $quoted = $quote;
    }
    if ($open !== null) {
        $blocks[] = $open;
    }

    return array_map(static fn(array $block): array => [$block[0], shownText($block[1])], $blocks);
}

/**
 * A block's Markdown as it reads, for its direction: a link's words, no image, no span with a direction of its own
 * (`dir="auto"` passes over it), and outside code no tags, the entities (&rlm;) as their characters.
 */
function shownText(string $markdown): string
{
    $text = (string) preg_replace('~<(\w+)\b[^>]*\sdir="[^"]*"[^>]*>.*?</\1>~su', '', $markdown);
    $text = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '', $text);
    $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $text);

    return outsideCode((string) preg_replace('~<(https?://[^>\s]+)>~', '$1', $text), static fn(string $prose): string => html_entity_decode(strip_tags($prose), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/**
 * The direction a text's first strong letter gives it, as the Unicode bidirectional algorithm reads it (digits and
 * marks are no strong letters): 'rtl' for one of a right-to-left script or the right-to-left mark, 'ltr' for any other
 * letter or the left-to-right mark; null for a text with none.
 */
function firstStrongDirection(string $text): ?string
{
    if (preg_match('/[\p{L}\x{200E}\x{200F}\x{061C}]/u', $text, $match) !== 1) {
        return null;
    }

    return preg_match('/^[\x{200F}\x{061C}\p{Arabic}\p{Hebrew}\p{Syriac}\p{Thaana}\p{Nko}\p{Samaritan}\p{Mandaic}\p{Adlam}]\z/u', $match[0]) === 1 ? 'rtl' : 'ltr';
}

/**
 * Whether a code span shows the wrong way round in a right-to-left line: one that starts or ends with a mark — not a
 * letter nor a digit — beside a left-to-right word (or none), which the line takes as its own and moves to the span's
 * other end (`--check` as `check--`). The same mark or a pair of brackets closing it on both ends shows as it is, so
 * what they hold is judged in their place (`"--check"` shows as `"check--"`, `{ "order": … }` as `{ … :"order" }`; `(x)`
 * and `"x"` as they are); a lone mark shows as it is too, and so does a mark beside a right-to-left word (a Persian message
 * quoted, `متن نمی‌تواند خالی باشد.`): it belongs where the line puts it, and `dir="ltr"` would move it.
 */
function movesRightToLeft(string $code, bool $span = true): bool
{
    // A space on both ends of the span is not shown (CommonMark).
    if ($span && strlen($code) > 2 && str_starts_with($code, ' ') && str_ends_with($code, ' ')) {
        $code = substr($code, 1, -1);
    }
    if (mb_strlen($code) < 2) {
        return false;
    }
    $first = mb_substr($code, 0, 1);
    $last = mb_substr($code, -1);
    $mark = static fn(string $character): bool => preg_match('/^[\p{L}\p{N}]\z/u', $character) !== 1;
    $pairs = ['(' => ')', '[' => ']', '{' => '}', '<' => '>', '«' => '»'];
    if ($mark($first) && ($first === $last || ($pairs[$first] ?? null) === $last)) {
        return movesRightToLeft(mb_substr($code, 1, -1), false);
    }
    if (!$mark($first) && !$mark($last)) {
        return false;
    }
    // The word nearest each end: firstStrongDirection() of the span, and of it read backwards — its words alone, an
    // invisible mark (&rlm;) being no word the mark could stay beside.
    $words = (string) preg_replace('/[\x{200E}\x{200F}\x{061C}]/u', '', $code);
    $backwards = implode('', array_reverse(mb_str_split($words)));

    return ($mark($first) && firstStrongDirection($words) !== 'rtl') || ($mark($last) && firstStrongDirection($backwards) !== 'rtl');
}

// --- the wiki --------------------------------------------------------------------------------------------------------

/**
 * The tree as GitHub's wiki has it, into `$dir` — a checkout of the wiki's repository: every page, its links to pages
 * written as the wiki names them (Page-Name, fa-Page-Name#anchor); a language's pages, sidebar and footer in its folder
 * (the wiki shows a folder's own _Sidebar.md and _Footer.md beside its pages, else the top's); and a page the tree no
 * longer has taken out of it, so the wiki is the tree and nothing else.
 */
function exportWiki(string $root, string $docs, string $dir): void
{
    $target = realpath($dir);
    if ($target === false || !is_dir($target . '/.git')) {
        fail("{$dir} is no checkout of a wiki: clone https://github.com/<owner>/<repo>.wiki.git there first.");
    }
    if ($target === realpath($root) || $target === realpath($docs)) {
        fail("{$dir} is this repository: the wiki's pages go to a checkout of the wiki's own repository.");
    }

    $files = [];
    foreach (pages($docs) as $page => $markdown) {
        $files[wikiFile($page)] = wikiMarkdown($page, $markdown);
    }
    // Files::in() leaves out the checkout's .git.
    $folders = array_filter(Files::in($target, folders: true), is_dir(...));
    foreach (['', ...array_map(static fn(string $folder): string => basename($folder) . '/', $folders)] as $folder) {
        foreach (Files::in(rtrim($target . '/' . $folder, '/'), '.md') as $file) {
            if (!isset($files[$folder . basename($file)])) {
                unlink($file);
                fwrite(STDOUT, 'Removed ' . $folder . basename($file) . "\n");
            }
        }
        $kept = array_filter(array_keys($files), static fn(string $file): bool => str_starts_with($file, $folder));
        if ($folder !== '' && $kept === [] && (scandir($target . '/' . $folder) ?: []) === ['.', '..']) {
            rmdir($target . '/' . $folder);
            fwrite(STDOUT, 'Removed ' . $folder . "\n");
        }
    }
    foreach ($files as $file => $markdown) {
        if (!is_dir(dirname($target . '/' . $file))) {
            mkdir(dirname($target . '/' . $file));
        }
        writeFile($target . '/' . $file, $markdown);
    }
    fwrite(STDOUT, sprintf("%d pages written to %s\n", count($files), $target));
}

/**
 * Where a page of the tree is in the wiki: English's at its top under its own name, a language's in its folder under a
 * name of its own, its code before it (fa/fa-Page-Name.md) — a wiki's page names are one namespace, whatever its
 * folders —, and a language's sidebar and footer in its folder as they are.
 */
function wikiFile(string $page): string
{
    $code = languageOf($page);
    $name = basename($page);

    return $code === '' ? $name : $code . '/' . (str_starts_with($name, '_') ? $name : $code . '-' . $name);
}

/** A page's name in the wiki, which its links are written with: Page-Name, fa-Page-Name. */
function wikiName(string $page): string
{
    $code = languageOf($page);

    return ($code === '' ? '' : $code . '-') . basename($page, '.md');
}

/**
 * A page as the wiki has it: its links to pages written with their names there; and on a right-to-left page each code
 * block in a left-to-right <div> — the wiki gives a page's paragraphs and blocks no direction of their own (GitHub's
 * view gives a block that names its language `dir="auto"`), so its code would take the page's.
 */
function wikiMarkdown(string $page, string $markdown): string
{
    $wiki = mapLinks($markdown, static function (string $target) use ($page): string {
        $link = isExternal($target) || str_starts_with($target, '#') ? null : resolveLink($page, $target);

        return $link === null ? $target : wikiName($link[0]) . ($link[1] === null ? '' : '#' . $link[1]);
    });
    $code = languageOf($page);
    if (directionOf($code) !== 'rtl') {
        return $wiki;
    }

    $lines = [];
    $fence = null;
    $indent = '';
    foreach (explode("\n", $wiki) as $line) {
        $edge = fenceEdge($line, $fence);
        if ($edge === 'opens') {
            $indent = substr($line, 0, strspn($line, ' '));
            array_push($lines, $indent . '<div dir="ltr">', '', $line);
        } elseif ($edge === 'closes') {
            array_push($lines, $line, '', $indent . '</div>', '');
        } else {
            $lines[] = $line;
        }
    }

    return implode("\n", $lines);
}

function writeFile(string $file, string $content): void
{
    if (file_put_contents($file, $content) === false) {
        fail("Could not write {$file}.");
    }
}

function fail(string $message): never
{
    fwrite(STDERR, "docs: {$message}\n");
    exit(1);
}
