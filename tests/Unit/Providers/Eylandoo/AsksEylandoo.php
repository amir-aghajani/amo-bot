<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Eylandoo;

use App\Modules\Providers\Drivers\Eylandoo\EylandooClient;
use App\Modules\Providers\Drivers\Eylandoo\EylandooProvider;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;

/** An Eylandoo panel that answers what a test queued, in the shapes its reference and its maker's bot show. */
trait AsksEylandoo
{
    private const BASE = 'https://eylan.test:5000';
    private const API_KEY = 'y0ur_s3cur3_ap1_k3y_h3r3';
    private const UUID = 'ba85c0cb-1529-4325-9da8-c0e229e6af5a';
    private const SB_PASSWORD = 'HngeNRKmOf/PqSiMftXV0Q==';
    private const TOKEN = '9f2c7be1a04d4c6f';

    private FakePanel $panel;

    /**
     * @param list<NetworkException|Response> $answers
     * @param int|null $most The most of an answer this host reads, bytes
     */
    private function provider(array $answers, ?string $subscriptionUrl = null, string $zone = 'Asia/Tehran', ?int $most = null): EylandooProvider
    {
        $connection = new PanelConnection(self::BASE, subscriptionUrl: $subscriptionUrl);

        return new EylandooProvider($this->client($answers, $connection, most: $most), $connection, new \DateTimeZone($zone));
    }

    /** @param list<NetworkException|Response> $answers */
    private function client(array $answers, PanelConnection $connection = new PanelConnection(self::BASE), string $key = self::API_KEY, ?int $most = null): EylandooClient
    {
        $this->panel = new FakePanel();
        foreach ($answers as $answer) {
            PanelFailures::queue($this->panel, $answer);
        }

        return new EylandooClient(new PanelHttp($this->panel->client(), new NullLogger(), $most), $connection, new PanelCredentials(AuthMode::Token, token: $key));
    }

    private static function json(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    private static function refusal(string $message, int $status): Response
    {
        return self::json(['success' => false, 'message' => $message], $status);
    }

    private static function gone(): Response
    {
        return self::refusal('User not found or permission denied', 404);
    }

    private static function done(): Response
    {
        return self::json(['success' => true, 'message' => 'User updated successfully']);
    }

    private static function made(string $name = 'amir_1'): Response
    {
        return self::json(['success' => true, 'message' => '1 user(s) created.', 'created_users' => [$name]]);
    }

    /** @param array<string, mixed> $resources */
    private static function stats(array $resources = []): Response
    {
        return self::json(['success' => true, 'total_users' => 19, 'active_users' => 13, 'allowed_resources' => $resources + [
            'nodes' => [['id' => 1, 'name' => 'eylan1', 'status' => 'online'], ['id' => 4, 'name' => 'eylan4', 'status' => 'offline']],
            'wg_instances' => [['id' => 1, 'name' => 'wg1', 'display_name' => 'WireGuard Default', 'port' => 51821, 'is_default' => true], ['id' => 2, 'name' => 'wg2', 'display_name' => 'Fast WG', 'port' => 6556, 'is_default' => false]],
            'singbox_inbounds' => [['id' => 4, 'tag' => 'reality-main', 'type' => 'vless', 'display_name' => 'Reality Main', 'listen_port' => 20001], ['id' => 5, 'tag' => 'ss-main', 'type' => 'shadowsocks', 'display_name' => '', 'listen_port' => 20002]],
        ]]);
    }

    /**
     * A user as the panel's single read tells it: 30 GB, two devices, no end, switched on.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function row(array $with = []): array
    {
        return $with + [
            'username' => 'amir_1', 'is_active' => true, 'is_online' => false, 'active_connections' => 0,
            'max_clients' => 2, 'data_limit' => 30, 'data_limit_unit' => 'GB',
            'download_bytes' => 700, 'upload_bytes' => 300, 'total_traffic_bytes' => 1000,
            'activation_type' => 'fixed_date', 'pending_activation_days' => null, 'first_connection_at_iso' => null,
            'expiry_date_actual_iso' => null, 'expiry_date_display' => null, 'remaining_days' => null,
            'enable_openvpn' => true, 'enable_singbox' => true, 'singbox_uuid' => self::UUID, 'singbox_password' => self::SB_PASSWORD, 'allowed_singbox_inbounds' => ['reality-main'],
        ];
    }

    /** @param array<string, mixed> $with */
    private static function user(array $with = []): Response
    {
        return self::json(['success' => true] + self::row($with));
    }

    private static function sub(string $token = self::TOKEN, string $name = 'amir_1'): Response
    {
        return self::json(['success' => true, 'sub_url' => "https://sub.eylan.test:2083/sub/{$token}/{$name}"]);
    }
}
