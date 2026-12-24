<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Tutorials\Models\TutorialPlatform;
use cebe\openapi\spec\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;

/**
 * A name a person gives a thing of the shop's must show something: one made of characters that draw nothing alone is
 * refused in the words of one left empty (Support\Text::blank()), whatever it names.
 */
final class AdminBlankNamesTest extends HttpTestCase
{
    /** Zero-width characters, a soft hyphen, a Hangul filler: nothing of it is drawn. */
    private const INVISIBLE = "\u{200B}\u{200C}\u{2060}\u{00AD}\u{3164}";

    /** The server's form again, only tried; and a batch named to delete it. */
    private const NOT_MADE = ['servers/test name', 'servers/custom/trial name', 'gift-codes/discard batch'];

    /** Stand in a form for a server that sells and for a device of the tutorials. */
    private const SERVER = 'the server';
    private const PLATFORM = 'the platform';

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> Where it is made, the rest of its form, and the name's field */
    public static function named(): iterable
    {
        yield 'a plan category' => ['plans/categories', [], 'name'];
        yield 'an agency level' => ['agency/levels', ['price_per_gb' => '2000'], 'name'];
        yield 'a loyalty tier' => ['loyalty/tiers', ['min_spent' => '0', 'discount_percent' => 0, 'cashback_percent' => 0], 'name'];
        yield 'a customer group' => ['customer-groups', [], 'name'];
        yield 'a gift with a purchase' => ['purchase-gifts', ['mode' => 'all', 'on_purchase' => true, 'on_renewal' => false, 'first_purchase_only' => false, 'enabled' => true, 'items' => [['kind' => 'days', 'amount' => 5]]], 'name'];
        yield 'a batch of gift codes' => ['gift-codes', ['count' => 1, 'kind' => 'wallet', 'amount' => '1000'], 'batch'];
        yield "a wheel's slice" => ['wheel/prizes', ['kind' => 'nothing', 'weight' => 1], 'label'];
        yield 'a sale' => ['sales', ['percent' => 10, 'enabled' => true], 'name'];
        yield 'a server' => ['servers', ['driver' => '3x-ui', 'base_url' => 'https://panel.example:2053/', 'auth_mode' => 'token', 'api_token' => 'tok-1', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true], 'name'];
        yield 'a payment method' => ['payment-methods', ['driver' => 'manual', 'cards' => [['number' => '6037997700001119', 'holder' => 'Ali', 'enabled' => true]]], 'label'];
        yield "a tutorials' platform" => ['tutorials/platforms', ['kind' => 'android'], 'name'];
        yield 'a plan' => ['plans', ['price' => '120000', 'duration_days' => 30, 'traffic_gb' => 30, 'ip_limit' => 1, 'is_active' => true, 'servers' => [['server_id' => self::SERVER, 'all_inbounds' => true]]], 'name'];
        yield 'a guide' => ['tutorials/guides', ['platform_id' => self::PLATFORM, 'body' => null, 'links' => [], 'is_active' => true], 'title'];
    }

    /** What the panels make and call by a name is refused a blank one: each request that makes one is tried here. */
    public function testEveryNamedThingThePanelsMakeIsTriedHere(): void
    {
        $named = [];
        foreach (self::apiDescription()->paths as $path => $item) {
            if (preg_match('~^/api/(?:admin|\{panel\})/([^{]+)\z~', (string) $path, $made) !== 1) {
                continue;
            }
            foreach ($item->post->requestBody->content ?? [] as $content) {
                $shapes = $content->schema->oneOf ?? [];
                foreach ($shapes === [] ? [$content->schema] : $shapes as $schema) {
                    self::assertInstanceOf(Schema::class, $schema);
                    foreach (array_intersect(['name', 'title', 'label', 'batch'], $schema->required ?? []) as $field) {
                        $named[] = "{$made[1]} {$field}";
                    }
                }
            }
        }
        $tried = array_map(static fn(array $case): string => "{$case[0]} {$case[2]}", array_values(iterator_to_array(self::named())));

        self::assertEqualsCanonicalizing(array_values(array_diff(array_unique($named), self::NOT_MADE)), $tried, 'something made with a name: give it a line in named()');
    }

    /** @param array<string, mixed> $form */
    #[DataProvider('named')]
    public function testANameOfInvisibleCharactersAloneIsRefusedAsNone(string $path, array $form, string $field): void
    {
        if (isset($form['servers'])) {
            $form['servers'] = [['server_id' => $this->sellingServer()->id] + $form['servers'][0]];
        }
        if (isset($form['platform_id'])) {
            $form['platform_id'] = TutorialPlatform::query()->firstOrFail()->id;
        }
        $refusal = function (string $name) use ($path, $form, $field): array {
            $answer = $this->postJson("/api/admin/{$path}", [$field => $name] + $form);
            self::assertSame(422, $answer->getStatusCode(), (string) $answer->getBody());

            return $this->decode($answer)['errors'];
        };

        $empty = $refusal('');
        self::assertSame([$field], array_keys($empty), 'nothing else of the form is wrong');
        self::assertSame($empty, $refusal(self::INVISIBLE));
    }

    /** The name on a card is what its customer checks before they pay it. */
    public function testACardsHolderShowsSomething(): void
    {
        $refusal = fn(string $holder): array => $this->decode($this->postJson('/api/admin/payment-methods', ['driver' => 'manual', 'label' => 'کارت', 'cards' => [['number' => '6037997700001119', 'holder' => $holder, 'enabled' => true]]]))['errors'] ?? [];

        self::assertNotSame([], $refusal(''));
        self::assertSame($refusal(''), $refusal(self::INVISIBLE));
    }
}
