<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Core\Exceptions\ValidationException;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedTutorial;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Tutorials\Support\Words;
use App\Support\Persian;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;

/**
 * The tutorials stage: each of the other bot's guides made a guide of «آموزش» through the shop's own editor
 * (Tutorials: its limits, a title once on its device), **switched off** for the owner to check before customers see it —
 * a device with no guide switched on is not shown either. Its device is the shop's of that very name, or one made for
 * it (switched on: it shows once one of its guides is; taken back with a guide refused). A guide of that very title on
 * its device already is the shop's, linked and left as it is; one that another of the other bot's guides became, or a
 * name the database only takes for the same (another emoji, another letter case), and the new one comes numbered
 * «(۲)». Its steps come as the other bot wrote them — as plain words when Telegram's HTML would refuse them —, and its
 * install links each as the editor takes one, a link it refuses named in the report.
 */
final class TutorialWriter
{
    private const KIND = 'tutorials';

    public function __construct(
        private readonly Tutorials $tutorials,
        private readonly Links $links,
        private readonly ConnectionInterface $db,
    ) {}

    public function write(Run $run, ImportedTutorial $tutorial): void
    {
        if ($run->broughtBefore(Links::TUTORIAL, self::KIND, $tutorial->key, TutorialGuide::class)) {
            return;
        }
        $title = Text::fit($tutorial->title, Tutorials::TITLE_MAX);
        [$links, $refused] = self::links($tutorial->links);
        try {
            // Its device (made for it, with its link), the guide and its link together: a guide refused takes back a device
            // made for it.
            $made = $this->db->transaction(function () use ($run, $tutorial, $title, $links): bool {
                $device = $this->device($run, $tutorial);
                $namesakes = TutorialGuide::query()->where('platform_id', $device)->where('title', $title)->get(['id', 'title']);
                $shops = $namesakes->first(fn(TutorialGuide $guide): bool => $guide->title === $title && !$this->claimed($run, $guide->id));
                if ($shops !== null) {
                    $this->links->add($run->import, Links::TUTORIAL, $tutorial->key, $shops->id);

                    return false;
                }
                $guide = $this->tutorials->createGuide([
                    'platform_id' => $device,
                    'title' => $namesakes->isEmpty() ? $title : self::free($title, Tutorials::TITLE_MAX, static fn(string $name): bool => TutorialGuide::query()->where('platform_id', $device)->where('title', $name)->exists()),
                    'body' => self::steps($tutorial->text),
                    'links' => $links,
                    'is_active' => false,
                ]);
                $this->links->add($run->import, Links::TUTORIAL, $tutorial->key, $guide->id);

                return true;
            });
        } catch (ValidationException $e) {
            $run->skipped(self::KIND, $tutorial->key, ProblemReason::Refused, "«{$title}»: " . Run::words($e));

            return;
        }
        if (!$made) {
            $run->linked(self::KIND);

            return;
        }
        $run->created(self::KIND);
        foreach ($refused as $why) {
            $run->problem(self::KIND, $tutorial->key, ProblemReason::Refused, "«{$title}»: {$why}");
        }
    }

    /**
     * The device the guide goes on, by its id: the one an earlier import linked (made again once the owner deleted it — a
     * guide cannot be without one), the shop's of its very name, or one made through the editor — under a name of its
     * own (free()) when the shop has one the database takes for the same (another emoji, another letter case). The
     * editor's refusal when none can be (the shop's devices full).
     *
     * @throws ValidationException
     */
    private function device(Run $run, ImportedTutorial $tutorial): int
    {
        $linked = $this->links->alive($run->import, Links::TUTORIAL_DEVICE, $tutorial->deviceKey, TutorialPlatform::class);
        if ($linked !== null) {
            return $linked;
        }
        $name = Text::fit($tutorial->device, Tutorials::NAME_MAX);
        $namesakes = TutorialPlatform::query()->where('name', $name)->get(['id', 'name']);
        $shops = $namesakes->first(static fn(TutorialPlatform $device): bool => $device->name === $name);
        $id = $shops->id ?? $this->tutorials->createPlatform([
            'name' => $namesakes->isEmpty() ? $name : self::free($name, Tutorials::NAME_MAX, static fn(string $taken): bool => TutorialPlatform::query()->where('name', $taken)->exists()),
            'is_active' => true,
        ])->id;
        $this->links->add($run->import, Links::TUTORIAL_DEVICE, $tutorial->deviceKey, $id);

        return $id;
    }

    /**
     * Whether a guide stands for another of the other bot's guides already (an import of this bot linked it): a second
     * one of its title is a guide of its own, never folded into the first.
     */
    private function claimed(Run $run, int $guide): bool
    {
        return $this->links->claims($run->import, Links::TUTORIAL, $guide);
    }

    /**
     * A name the database has free (`$taken` asks it, as its unique index compares): numbered «(۲)», «(۳)»… after the
     * name, cut to leave the number room; the name itself when every number is taken, for the editor to refuse.
     *
     * @param \Closure(string): bool $taken
     */
    private static function free(string $name, int $max, \Closure $taken): string
    {
        for ($n = 2; $n <= Limits::GUIDES; $n++) {
            $number = ' (' . Persian::number($n) . ')';
            $numbered = Text::fit($name, $max - mb_strlen($number)) . $number;
            if (!$taken($numbered)) {
                return $numbered;
            }
        }

        return $name;
    }

    /** The steps as the editor takes them: as written, or — HTML Telegram would refuse — the same words, plain. */
    private static function steps(?string $text): ?string
    {
        if ($text === null || TelegramHtml::problem($text) === null) {
            return $text;
        }

        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * The install links the editor takes — a label of its length, a public web address —, Limits::LINKS at most; and
     * why each other one is not.
     *
     * @param list<array{label: string, url: string}> $given
     * @return array{list<array{label: string, url: string}>, list<string>}
     */
    private static function links(array $given): array
    {
        $kept = [];
        $refused = [];
        foreach ($given as $link) {
            $label = Text::fit(trim($link['label']), Tutorials::LINK_LABEL_MAX);
            $url = trim($link['url']);
            $problem = count($kept) >= Limits::LINKS ? 'هر آموزش حداکثر ' . Persian::number(Limits::LINKS) . ' لینک نصب دارد.' : Words::webAddressProblem($url, 'آدرس لینک');
            if ($problem !== null) {
                $refused[] = "«{$label}» " . Run::isolate($url) . ": {$problem}";

                continue;
            }
            $kept[] = ['label' => $label, 'url' => $url];
        }

        return [$kept, $refused];
    }
}
