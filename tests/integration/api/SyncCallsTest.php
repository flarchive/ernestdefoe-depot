<?php

namespace ErnestDefoe\Depot\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Depot\Service\Http;
use Flarum\Testing\integration\ConsoleTestCase;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * What the hourly depot:sync-github run asks the outside world, counted call
 * by call: no network, a recording client answers from canned documents.
 */
class SyncCallsTest extends ConsoleTestCase
{
    /** @var list<string> every URL asked for */
    public array $calls = [];

    /** @var array<string, array> Packagist p2 versions, by package */
    public array $packagist = [];

    /** @var array<string, array|null> forge releases by repository; null = not on the forge */
    public array $forge = [];

    /** When true, the forge answers 500 to everything. */
    public bool $forgeDown = false;

    /** @var array<string, array> GitHub releases by repository */
    public array $github = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-depot');

        $now = Carbon::now();
        $files = $versions = [];
        foreach (range(1, 30) as $id) {
            $files[] = ['id' => $id, 'user_id' => 1, 'title' => "Ext $id", 'slug' => "ext-$id", 'source' => 'github', 'repo' => "acme/ext-$id",
                'package' => "acme/ext-$id", 'approved_at' => $now, 'latest_version_id' => $id, 'wants_thread' => 0, 'created_at' => $now,
                'synced_at' => $now->copy()->subHours(2), 'stats_synced_at' => $now->copy()->subHours(2)];
            $versions[] = ['id' => $id, 'file_id' => $id, 'version' => '1.0.0', 'url' => 'https://example.com/x.zip', 'created_at' => $now->copy()->subWeek()];
            $this->packagist["acme/ext-$id"] = [['version' => 'v1.0.0', 'version_normalized' => '1.0.0.0', 'time' => $now->copy()->subWeek()->toIso8601String(), 'dist' => ['url' => "https://api.github.com/repos/acme/ext-$id/zipball/abc"]]];
            $this->github["acme/ext-$id"] = [];
        }

        $this->prepareDatabase([
            'depot_files' => $files,
            'depot_versions' => $versions,
        ]);
    }

    /** Runs the hourly sync against the canned documents and returns the URLs it asked for. */
    private function syncHour(): array
    {
        $test = $this;
        $this->app()->getContainer()->instance(Http::class, new class($test) extends Http {
            public function __construct(private SyncCallsTest $test)
            {
            }

            public function get(string $url, array $options = []): ResponseInterface
            {
                return $this->test->answer($url);
            }
        });

        // As on ernestdefoe.online: a GitHub token, and the forge's address and token.
        $settings = $this->app()->getContainer()->make('flarum.settings');
        $settings->set('ernestdefoe-depot.github_token', 'test-github-token');
        $settings->set('ernestdefoe-depot.forge_url', 'https://forge.example');
        $settings->set('ernestdefoe-depot.forge_token', 'test-forge-token');

        $this->calls = [];
        $this->runCommand(['command' => 'depot:sync-github']);

        return $this->calls;
    }

    public function answer(string $url): ResponseInterface
    {
        $this->calls[] = $url;
        $json = fn ($data) => new Response(200, ['Content-Type' => 'application/json'], json_encode($data));
        $missing = fn () => throw new ClientException('Not Found', new Request('GET', $url), new Response(404));

        if (preg_match('#^https://repo\.packagist\.org/p2/(.+)\.json$#', $url, $m)) {
            return $json(['packages' => [$m[1] => $this->packagist[$m[1]] ?? []]]);
        }
        if (preg_match('#^https://packagist\.org/packages/.+/stats#', $url)) {
            return $json(['downloads' => ['total' => 10], 'labels' => [], 'values' => []]);
        }
        if ($this->forgeDown && str_starts_with($url, 'https://forge.example')) {
            throw new \GuzzleHttp\Exception\ServerException('Down', new Request('GET', $url), new Response(500));
        }
        if (preg_match('#^https://forge\.example/api/v1/repos/(.+)/releases#', $url, $m)) {
            return isset($this->forge[$m[1]]) ? $json($this->forge[$m[1]]) : $missing();
        }
        if (preg_match('#^https://api\.github\.com/repos/([^/]+/[^/]+)/releases#', $url, $m)) {
            return $json($this->github[$m[1]] ?? []);
        }
        if (preg_match('#^https://api\.github\.com/repos/([^/]+/[^/]+)$#', $url)) {
            return $json(['private' => false]);
        }

        return $missing();
    }

    private function callsTo(array $calls, string $host): int
    {
        return count(array_filter($calls, fn ($u) => str_contains($u, $host)));
    }

    #[Test]
    public function an_hour_with_nothing_new_asks_github_nothing(): void
    {
        $calls = $this->syncHour();

        $summary = sprintf('steady hour: github=%d packagist=%d forge=%d total=%d; first github calls: %s',
            $this->callsTo($calls, 'api.github.com'), $this->callsTo($calls, 'packagist.org'), $this->callsTo($calls, 'forge.example'), count($calls),
            implode(' ', array_slice(array_values(array_filter($calls, fn ($u) => str_contains($u, 'api.github.com'))), 0, 3)));
        $this->assertSame(0, $this->callsTo($calls, 'api.github.com'), $summary);
        $this->assertSame(0, $this->callsTo($calls, 'forge.example'), $summary);
    }

    /** Puts a new release on Packagist for ext-1, newest first as Packagist lists them. */
    private function release(string $tag, string $normalized = '1.1.0.0'): void
    {
        array_unshift($this->packagist['acme/ext-1'], ['version' => $tag, 'version_normalized' => $normalized, 'time' => Carbon::now()->toIso8601String(), 'dist' => ['url' => 'https://api.github.com/repos/acme/ext-1/zipball/def']]);
    }

    private function versionsOf(int $file): array
    {
        return $this->database()->table('depot_versions')->where('file_id', $file)->orderBy('id')->pluck('version')->all();
    }

    #[Test]
    public function a_new_release_reads_its_notes_from_the_forge_and_not_github(): void
    {
        $this->release('v1.1.0');
        $this->forge['acme/ext-1'] = [['tag_name' => 'v1.1.0', 'body' => "### Added\n- Dark mode", 'id' => 9]];

        $calls = $this->syncHour();

        $this->assertSame(0, $this->callsTo($calls, 'api.github.com'));
        $this->assertSame(1, $this->callsTo($calls, 'forge.example'));
        $this->assertSame(['1.0.0', '1.1.0'], $this->versionsOf(1));
        $row = $this->database()->table('depot_versions')->where('file_id', 1)->where('version', '1.1.0')->first();
        $this->assertSame(['Dark mode'], json_decode($row->changelog, true)['added']);
        // The public page, never the forge's.
        $this->assertSame('https://github.com/acme/ext-1/releases/tag/v1.1.0', $row->release_url);
        $this->assertNull($row->github_release_id);
    }

    #[Test]
    public function a_repository_not_on_the_forge_yet_costs_one_github_call(): void
    {
        $this->release('1.1.0');
        $this->github['acme/ext-1'] = [['tag_name' => '1.1.0', 'body' => "### Fixed\n- A crash", 'id' => 77]];

        $calls = $this->syncHour();

        $this->assertSame(1, $this->callsTo($calls, 'api.github.com'));
        $this->assertSame(['1.0.0', '1.1.0'], $this->versionsOf(1));
        $this->assertSame(77, (int) $this->database()->table('depot_versions')->where('file_id', 1)->where('version', '1.1.0')->value('github_release_id'));
    }

    #[Test]
    public function a_beta_on_packagist_is_not_a_release(): void
    {
        $this->release('v1.1.0-beta.1', '1.1.0.0-beta1');

        $calls = $this->syncHour();

        $this->assertSame(['1.0.0'], $this->versionsOf(1));
        $this->assertSame(0, $this->callsTo($calls, 'forge.example') + $this->callsTo($calls, 'api.github.com'));
    }

    #[Test]
    public function a_file_without_a_package_is_read_from_github_at_most_daily(): void
    {
        $this->database()->table('depot_files')->where('id', 30)->update(['package' => null, 'stats_synced_at' => Carbon::now()]);
        $this->assertSame(0, $this->callsTo(array_filter($this->syncHour(), fn ($u) => str_contains($u, 'ext-30')), 'api.github.com'), 'synced two hours ago');

        $this->database()->table('depot_files')->where('id', 30)->update(['synced_at' => Carbon::now()->subDays(2)]);
        $this->assertGreaterThan(0, $this->callsTo(array_filter($this->syncHour(), fn ($u) => str_contains($u, 'ext-30')), 'api.github.com'), 'synced two days ago');
    }

    #[Test]
    public function the_forge_being_down_waits_for_the_next_hour_instead_of_asking_github(): void
    {
        $this->release('v1.1.0');
        $this->forgeDown = true;

        $calls = $this->syncHour();

        $this->assertSame(0, $this->callsTo($calls, 'api.github.com'));
        $this->assertSame(['1.0.0'], $this->versionsOf(1));
    }
}
