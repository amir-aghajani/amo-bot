<?php

declare(strict_types=1);

namespace App\Modules\Updates;

use App\Core\Config\ConfigFile;
use App\Core\Http\Urls;
use App\Core\Security\Encrypter;
use App\Core\Support\FileLock;
use App\Core\Support\Files;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Services\OnlineInvoices;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * What the payment gateways say while an update holds the shop, kept to be heard once it is open (Tasks\
 * HearHeldRequestsTask): a webhook may be a gateway's one word, tried a few times over a few minutes, and what a customer's
 * return names its only copy. A request is kept as it came — nothing of it read or trusted but its address — in a file of
 * its own under storage/, encrypted (its headers may carry a key), its database being the one under repair. A payment's
 * callback is kept only with the payment's own secret in its address; the webhooks, whose signatures the database's keys
 * check, are kept unproven, so each kind has its bounds. Nothing kept is ever logged.
 */
final class HeldRequests
{
    /** The folder's path from the app's; public/index.php keeps there before there is a container. */
    public const FOLDER = 'storage/held-requests';

    /** The drivers whose gateways have a webhook of their own (Payments\Contracts\SignedWebhook, NamingWebhook). */
    public const WEBHOOKS = ['cryptopay', 'nowpayments', 'rialit', 'variza'];

    /** The apps that forward a bank's SMS to an address of its own (Payments\Deposits). */
    public const DEPOSITS = ['forapp'];

    /** The most requests of one kind kept, and of one payment's callbacks: different ones, a repeat is the one kept. */
    public const MOST = 500;
    public const MOST_OF_A_PAYMENT = 10;

    /** The most bytes one request may have, and one kind's all together. */
    public const BYTES = 65_536;
    public const MOST_BYTES = 8_388_608;

    /** A kept request's file: when it came (microseconds), what tells it from another, and how many times it was heard. */
    private const FILE = '/^(\d{16})-([0-9a-f]{32})\.(\d+)\z/';

    private const LOCK = 'keep.lock';

    /** The mark that a request found no room, for the task to say so. */
    private const FULL = 'full';

    public function __construct(
        private readonly string $folder,
        private readonly Encrypter $encrypter,
    ) {}

    /** The app's in the folder `$root`, on its config.php alone: before the app is loaded (public/index.php). */
    public static function in(string $root): self
    {
        // As the app decides at its boot who may read what it writes.
        Files::ownerOnly(Files::processOwns($root));
        $key = ConfigFile::load($root . '/config.php')['APP_KEY'] ?? null;

        return new self($root . '/' . self::FOLDER, Encrypter::fromKey(is_string($key) ? $key : ''));
    }

    /** Keep the request PHP is answering, read off its own variables; as keep(). */
    public function keepThis(): ?string
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (is_string($value) && (str_starts_with($name, 'HTTP_') || in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true))) {
                $headers[strtolower(strtr(str_starts_with($name, 'HTTP_') ? substr($name, 5) : $name, '_', '-'))] = $value;
            }
        }
        $address = explode('?', (string) ($_SERVER['REQUEST_URI'] ?? ''), 2);

        return $this->keep(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $address[0],
            $address[1] ?? '',
            $headers,
            (string) file_get_contents('php://input', length: self::BYTES + 1),
            $_POST,
        );
    }

    /** Keep the request; as keep(). */
    public function keepRequest(Request $request): ?string
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $form = $request->getParsedBody();

        return $this->keep(
            $request->getMethod(),
            $request->getUri()->getPath(),
            $request->getUri()->getQuery(),
            array_map(static fn(array $values): string => implode(', ', $values), array_change_key_case($request->getHeaders())),
            $body->read(self::BYTES + 1),
            is_array($form) ? $form : [],
        );
    }

    /**
     * What the gateway is answered once its request is kept, so it stops sending it: the shape its own controller answers
     * it, by the kind keep() gave — nothing paid yet, as far as the shop says.
     *
     * @return array<string, bool>
     */
    public static function answer(string $kind): array
    {
        return match (true) {
            str_starts_with($kind, 'callback-') => ['paid' => false],
            $kind === 'rikhtam' => ['ok' => true],
            default => ['received' => true],
        };
    }

    /** Whether the address is one a customer's browser comes back from a gateway to. */
    public static function isReturn(string $path): bool
    {
        return self::matched(Urls::PAYMENT_CALLBACK, rawurldecode($path)) !== null;
    }

    /**
     * The requests kept, in the order they came.
     *
     * @return list<string> Their files
     */
    public function kept(): array
    {
        $files = [];
        foreach (Files::in($this->folder, folders: true) as $kind) {
            foreach (is_dir($kind) ? Files::in($kind) : [] as $file) {
                if (preg_match(self::FILE, basename($file)) === 1) {
                    $files[] = $file;
                }
            }
        }
        usort($files, static fn(string $a, string $b): int => basename($a) <=> basename($b));

        return $files;
    }

    /**
     * The turn to hear them, one process at a time; null while another has it.
     *
     * @throws \RuntimeException when the folder keeps no lock
     */
    public function hearing(): ?FileLock
    {
        return FileLock::take($this->folder . '/hear.lock');
    }

    /** The kind a kept request's file is of: `callback-<payment>`, `webhook-<driver>`, `deposits` or `rikhtam`. */
    public static function kindOf(string $file): string
    {
        return basename(dirname($file));
    }

    /**
     * Take a kept request to be heard: counted before it is, so one that kills the process is not heard without end. Its
     * file as it is now, how many times it was heard before, and the request; null for one that cannot be read (another
     * APP_KEY, half a file), which goes.
     *
     * @return array{file: string, heard: int, request: array{method: string, path: string, query: string, headers: array<string, string>, body: string}}|null
     * @throws \RuntimeException when its folder is not writable: it would be heard again and again
     */
    public function take(string $file): ?array
    {
        if (preg_match(self::FILE, basename($file), $name) !== 1) {
            return null;
        }
        $counted = sprintf('%s/%s-%s.%d', dirname($file), $name[1], $name[2], (int) $name[3] + 1);
        if (!@rename($file, $counted)) {
            throw new \RuntimeException('A request kept while the shop was held cannot be counted as heard: its folder is not writable.');
        }
        try {
            $request = json_decode($this->encrypter->decrypt(Files::read($counted) ?? ''), true, flags: JSON_THROW_ON_ERROR);
            $request['body'] = (string) base64_decode($request['body'], true);
        } catch (\Throwable) {
            $this->done($counted);

            return null;
        }

        return ['file' => $counted, 'heard' => (int) $name[3], 'request' => $request];
    }

    /** A kept request heard, or given up on: it goes, and its kind's folder with the last of them. */
    public function done(string $file): void
    {
        Files::delete($file);
        @rmdir(dirname($file));
    }

    /** Whether a request found no room since this was last asked. */
    public function wasFull(): bool
    {
        $mark = $this->folder . '/' . self::FULL;

        return is_file($mark) && Files::delete($mark);
    }

    /**
     * Keep the request — to one of the gateways' addresses, whatever prefix the shop runs under —, once however often it
     * comes. Its kind; null when it is none of theirs, or could not be kept (no room, no key, a folder not writable): it is
     * then refused, to be sent again. `$form`: what PHP read of the body where it left none (a multipart form).
     *
     * @param array<string, string> $headers By lower-case name
     * @param array<array-key, mixed> $form
     */
    private function keep(string $method, string $path, string $query, array $headers, string $body, array $form): ?string
    {
        $found = $this->kind($method, rawurldecode($path), $query);
        if ($found === null || !$this->encrypter->isReady()) {
            return null;
        }
        [$kind, $address] = $found;
        if ($body === '' && $form !== []) {
            $body = http_build_query($form);
            $headers['content-type'] = 'application/x-www-form-urlencoded';
        }
        unset($headers['cookie'], $headers['content-length'], $headers['transfer-encoding']);
        $request = json_encode(['method' => $method, 'path' => $address, 'query' => $query, 'headers' => $headers, 'body' => base64_encode($body)], JSON_INVALID_UTF8_SUBSTITUTE);
        if ($request === false || strlen($body) > self::BYTES || strlen($request) > 2 * self::BYTES) {
            return null;
        }

        $lock = FileLock::wait($this->folder . '/' . self::LOCK);
        if ($lock === null) {
            return null;
        }
        try {
            return $this->write($kind, substr(hash('sha256', implode("\n", [$method, $address, $query, $body])), 0, 32), $request) ? $kind : null;
        } catch (\RuntimeException) {
            return null;
        } finally {
            $lock->release();
        }
    }

    /** @throws \RuntimeException when it cannot be written */
    private function write(string $kind, string $digest, string $request): bool
    {
        $folder = $this->folder . '/' . $kind;
        $files = Files::in($folder);
        foreach ($files as $file) {
            if (preg_match(self::FILE, basename($file), $name) === 1 && $name[2] === $digest) {
                return true;
            }
        }
        $payload = $this->encrypter->encrypt($request);
        $most = str_starts_with($kind, 'callback-') ? self::MOST_OF_A_PAYMENT : self::MOST;
        if (count($files) >= $most || array_sum(array_map(static fn(string $file): int => (int) @filesize($file), $files)) + strlen($payload) > self::MOST_BYTES) {
            Files::writeAtomically($this->folder . '/' . self::FULL, '');

            return false;
        }
        Files::writeAtomically(sprintf('%s/%016d-%s.0', $folder, (int) (microtime(true) * 1_000_000), $digest), $payload);

        return true;
    }

    /**
     * The kind of request it is, and its address from the app's root; null for one that is not the gateways' — or a
     * callback without its payment's secret, or the link that leads a customer on to pay, which names nothing.
     *
     * @return array{string, string}|null
     */
    private function kind(string $method, string $path, string $query): ?array
    {
        $callback = self::matched(Urls::PAYMENT_CALLBACK, $path);
        if ($callback !== null) {
            parse_str($query, $named);
            $kept = in_array($method, ['GET', 'POST'], true) && !isset($named[OnlineRequest::VIA_SHOP])
                && $this->encrypter->isReady() && OnlineInvoices::isSecretOf($this->encrypter, (int) $callback['payment'], $callback['secret']);

            return $kept ? ['callback-' . (int) $callback['payment'], $callback[0]] : null;
        }
        if ($method !== 'POST') {
            return null;
        }
        $webhook = self::matched(Urls::PAYMENT_WEBHOOK, $path);
        if ($webhook !== null) {
            return in_array($webhook['driver'], self::WEBHOOKS, true) ? ['webhook-' . $webhook['driver'], $webhook[0]] : null;
        }
        $deposit = self::matched(Urls::DEPOSIT_WEBHOOK, $path);
        if ($deposit !== null) {
            return in_array($deposit['source'], self::DEPOSITS, true) ? ['deposits', $deposit[0]] : null;
        }
        $rikhtam = self::matched(Urls::RIKHTAM_WEBHOOK, $path);

        return $rikhtam === null ? null : ['rikhtam', $rikhtam[0]];
    }

    /**
     * The path's end when it is one of the pattern's addresses ([0]), with what its placeholders took; null when it is not.
     *
     * @return array<array-key, string>|null
     */
    private static function matched(string $pattern, string $path): ?array
    {
        $address = (string) preg_replace_callback(Urls::PLACEHOLDER, static fn(array $placeholder): string => sprintf('(?<%s>%s)', $placeholder[1], $placeholder[2] ?? '[^/]+'), $pattern);

        return preg_match('~' . $address . '\z~', $path, $taken) === 1 ? $taken : null;
    }
}
