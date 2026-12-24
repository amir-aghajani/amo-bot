<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Core\Exceptions\ValidationException;
use App\Modules\Imports\Choices;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedPanel;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Subscriptions\Services\TestServers;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;

/**
 * The servers stage: each panel of the other bot the owner chose to add becomes a server of the shop, through the
 * servers' own form and first check (ServerService), named as the other bot named it, switched off when the other bot
 * had closed it to new sales, with its capacity and the terms of the free tests the other bot gave there (TestServers;
 * none it could not hold), those tests switched off as on a server added by hand: free service is the owner's to switch
 * on. One the form refuses, or whose panel does not answer, is not kept — its services stay behind (panel_skipped); one
 * a step was cut short on before its panel answered is asked again by the next. Linked by the panel's address
 * (Run::serverKey()): a later import finds it again whatever the panel is called — and, deleted since, adds it again: the
 * owner chose «افزودن» for it in this import.
 */
final class ServerWriter
{
    private const KIND = 'servers';

    /** Where kept() keeps a panel's free tests, apart from the server form's fields. */
    private const TESTS = 'tests';

    public function __construct(
        private readonly ServerService $servers,
        private readonly TestServers $tests,
        private readonly Links $links,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * What an import keeps of a panel to add it as a server (imports.panels, encrypted): its connector's connection,
     * whether it sells and how much — the server form's own switch and capacity —, and the free tests it gave (the
     * server's test form's values).
     *
     * @return array<string, mixed>
     */
    public static function kept(ImportedPanel $panel): array
    {
        return ['is_active' => $panel->active, 'capacity' => $panel->capacity] + ($panel->test === null ? [] : [self::TESTS => $panel->test]) + $panel->connection;
    }

    /** @param array<string, mixed> $panel A panel of the survey (Survey::toArray()) */
    public function write(Run $run, array $panel): void
    {
        $key = (string) ($panel['key'] ?? '');
        if ($run->choices->action($key) !== Choices::ADD) {
            return;
        }
        $link = Run::serverKey($panel);
        $added = $this->links->alive($run->import, Links::SERVER, $link, Server::class);
        $server = $added === null ? null : Server::query()->find($added);
        if ($server !== null && $server->last_checked_at !== null) {
            $run->linked(self::KIND);

            return;
        }
        $server ??= $this->add($run, $panel, $key, $link);
        if ($server === null) {
            return;
        }

        // Asked after the commit: a panel's answer may take its time, no transaction waits on it.
        $probe = $this->servers->check($server);
        if (!$probe['ok']) {
            // Not answering, it would only be a server nothing can be sold on: the owner adds it once its panel answers.
            $this->db->transaction(function () use ($run, $server, $link): void {
                $this->servers->delete($server);
                $this->links->drop($run->import, Links::SERVER, $link);
            });
            $run->skipped(self::KIND, $key, ProblemReason::ServerNotAdded, ProviderErrorPresenter::join((string) $probe['error'], (string) $probe['error_detail']));

            return;
        }
        $run->created(self::KIND);
    }

    /**
     * The panel made a server, with its free tests' terms and its link, not asked anything yet; null when the servers'
     * form refuses it (named in the report).
     *
     * @param array<string, mixed> $panel A panel of the survey
     */
    private function add(Run $run, array $panel, string $key, string $link): ?Server
    {
        $name = Text::fit(trim((string) ($panel['name'] ?? '')) !== '' ? trim((string) $panel['name']) : $key, ServerService::NAME_MAX);
        $connection = $run->connection($key);
        $tests = $connection[self::TESTS] ?? null;
        unset($connection[self::TESTS]);
        try {
            // The server's own fields around the connector's: its name, and switched on as a new server is unless kept off;
            // then its free tests' terms as the other bot gave them, switched off, through the servers' test form.
            return $this->db->transaction(function () use ($run, $panel, $name, $link, $connection, $tests): Server {
                $server = $this->servers->create(['driver' => $panel['driver'] ?? '', 'name' => $name] + $connection + ['is_active' => true]);
                if (is_array($tests)) {
                    // Read back first: the form judges the input beside what the new row keeps (its columns' defaults).
                    $this->tests->update($server->refresh(), ['test_enabled' => false] + $tests);
                }
                $this->links->add($run->import, Links::SERVER, $link, $server->id);

                return $server;
            });
        } catch (ValidationException $e) {
            $run->skipped(self::KIND, $key, ProblemReason::ServerNotAdded, Run::words($e));

            return null;
        }
    }
}
