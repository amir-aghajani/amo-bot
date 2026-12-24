<?php

declare(strict_types=1);

namespace Tests\Feature\CustomerCards;

use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Models\User;
use Tests\BotTestCase;

/**
 * What the tests of a customer's card in the report group share: the group with its topics, its bot admin (@boss), the
 * presses under a card and the replies to the questions the card asks.
 */
abstract class CustomerCardTestCase extends BotTestCase
{
    /** A card of the bot's in the group, under which the buttons are pressed. */
    protected const CARD = 5252;

    /** @var array<string, int> The group's topics' threads, by topic */
    protected array $threads;

    /** The report group's bot admin. */
    protected User $boss;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->threads = $this->reportGroup();
        $this->boss = $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
    }

    /** A press on the card's buttons, by the report group's bot admin unless told otherwise. */
    protected function press(string $data, int $from = self::GROUP_ADMIN): Update
    {
        return $this->groupTap($data, self::CARD, $this->threads['users'], $from);
    }

    /** A reply to the bot's question `$prompt`, by the report group's bot admin unless told otherwise. */
    protected function reply(int $prompt, string $text, int $from = self::GROUP_ADMIN): Update
    {
        return $this->groupReply('…', $text, $this->threads['users'], $prompt, $from);
    }

    /** The message id of the latest question a card asked; with none the test fails — a reply to nothing would change nothing whatever the bot does. */
    protected function prompt(): int
    {
        return (int) ($this->question()->message_id ?? self::fail('The card asked no question.'));
    }

    /** The latest question a card asked, as it was recorded. */
    protected function question(): ?ReportMessage
    {
        return ReportMessage::query()->where('ref', 'like', 'ask:%')->latest('id')->first();
    }

    /** @return list<list<string>> The labels of the buttons the n-th call put under the card, row by row. */
    protected function labels(int $call = 0): array
    {
        return array_map(static fn(array $row): array => array_column($row, 'text'), $this->inlineKeyboard($call));
    }
}
