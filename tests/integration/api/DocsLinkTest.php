<?php

namespace ErnestDefoe\Depot\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Depot\Content\KbLinks;
use Flarum\Extend;
use Flarum\Http\RouteCollection;
use Flarum\Http\UrlGenerator;
use Flarum\Testing\integration\TestCase;
use Illuminate\Container\Container as Illuminate;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Test;

/**
 * A file links its Knowledge Base article (/kb/ext-<repo>) on its page, in
 * what crawlers read and in its structured data, only while that article is
 * published. The Knowledge Base is proprietary and not installable here, so
 * its table and route are stand-ins.
 */
class DocsLinkTest extends TestCase
{
    private object $kbContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-depot');
        $this->extend((new Extend\Frontend('forum'))->route('/kb/{slug}', 'kb.article'));

        $now = Carbon::now();
        $file = fn (int $id, string $slug, string $repo) => [
            'id' => $id, 'category_id' => 1, 'user_id' => 1, 'title' => ucfirst($slug), 'slug' => $slug, 'tagline' => 'Tagline',
            'source' => 'github', 'repo' => $repo, 'licence' => 'MIT', 'compat' => '["2.x"]', 'approved_at' => $now, 'wants_thread' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ];

        $this->prepareDatabase([
            'depot_categories' => [['id' => 1, 'name' => 'Extensions', 'slug' => 'extensions', 'position' => 0, 'file_count' => 3]],
            'depot_files' => [
                $file(1, 'documented', 'ernestdefoe/documented'),
                $file(2, 'drafted', 'ernestdefoe/drafted'),
                $file(3, 'undocumented', 'ernestdefoe/undocumented'),
            ],
        ]);
    }

    protected function tearDown(): void
    {
        // Later tests count files and categories: leave the tables as they were found.
        $db = $this->app()->getContainer()->make(ConnectionInterface::class);
        $db->table('depot_files')->whereIn('id', [1, 2, 3])->delete();
        $db->table('depot_categories')->where('id', 1)->delete();
        $db->getSchemaBuilder()->dropIfExists('kb_articles');

        parent::tearDown();
    }

    /** Boots the forum, then stands in for the Knowledge Base: its table, its articles, and "enabled". */
    private function withKnowledgeBase(bool $enabled = true): void
    {
        $container = $this->app()->getContainer();
        $db = $container->make(ConnectionInterface::class);
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable('kb_articles')) {
            $schema->create('kb_articles', function (Blueprint $t) {
                $t->increments('id');
                $t->string('slug');
                $t->string('status', 20);
                $t->timestamp('published_at')->nullable();
            });
        }
        $db->table('kb_articles')->delete();
        $db->table('kb_articles')->insert([
            ['slug' => 'ext-documented', 'status' => 'published', 'published_at' => Carbon::now()->subDay()],
            ['slug' => 'ext-drafted', 'status' => 'draft', 'published_at' => null],
        ]);

        // Disabled = the forum has no kb.article route: a container whose forum routes are empty.
        if ($enabled) {
            $this->kbContainer = $container;
        } else {
            $this->kbContainer = new Illuminate();
            $this->kbContainer->instance('flarum.forum.routes', new RouteCollection());
        }
        $cache = $container->make(Repository::class);
        $cache->forget(KbLinks::CACHE_KEY);
        $container->instance(KbLinks::class, new KbLinks($this->kbContainer, $db, $cache, $container->make(UrlGenerator::class)));
    }

    private function page(string $slug): string
    {
        return (string) $this->send($this->request('GET', "/downloads/f/$slug"))->getBody();
    }

    private function api(string $slug): array
    {
        $body = json_decode((string) $this->send($this->request('GET', '/api/depot/file')->withQueryParams(['slug' => $slug]))->getBody(), true);

        return $body['data'] ?? $body;
    }

    /** @return array<string, mixed> */
    private function software(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        foreach ($m[1] as $json) {
            $data = json_decode(html_entity_decode($json), true);
            if (($data['@type'] ?? null) === 'SoftwareApplication') {
                return $data;
            }
        }

        return [];
    }

    #[Test]
    public function a_published_article_is_linked_on_the_page_for_crawlers_and_in_structured_data(): void
    {
        $this->withKnowledgeBase();

        $html = $this->page('documented');

        $this->assertStringContainsString('<a href="http://localhost/kb/ext-documented">', $html);
        $this->assertSame(['@type' => 'CreativeWork', 'url' => 'http://localhost/kb/ext-documented'], $this->software($html)['softwareHelp'] ?? null);
        $this->assertSame('http://localhost/kb/ext-documented', $this->api('documented')['docsUrl']);
    }

    #[Test]
    public function a_draft_or_missing_article_is_not_linked(): void
    {
        $this->withKnowledgeBase();

        foreach (['drafted', 'undocumented'] as $slug) {
            $html = $this->page($slug);
            $this->assertStringNotContainsString('/kb/ext-', $html, $slug);
            $this->assertArrayNotHasKey('softwareHelp', $this->software($html), $slug);
            $this->assertNull($this->api($slug)['docsUrl'], $slug);
        }
    }

    /** Counts the queries that read the articles while $run runs, outside the HTTP stack (which resets the log). */
    private function articleReads(callable $run): int
    {
        $db = $this->app()->getContainer()->make(ConnectionInterface::class);
        $db->flushQueryLog();
        $db->enableQueryLog();
        $run();
        $reads = count(array_filter($db->getQueryLog(), fn ($q) => str_contains($q['query'], 'kb_articles')));
        $db->disableQueryLog();

        return $reads;
    }

    #[Test]
    public function without_the_knowledge_base_nothing_is_linked_and_its_table_is_not_read(): void
    {
        $this->withKnowledgeBase(enabled: false);

        $this->assertStringNotContainsString('/kb/ext-', $this->page('documented'));
        $this->assertNull($this->api('documented')['docsUrl']);

        $links = $this->app()->getContainer()->make(KbLinks::class);
        $files = \ErnestDefoe\Depot\Model\File::query()->get();
        $this->assertSame(0, $this->articleReads(fn () => $files->each(fn ($f) => $this->assertNull($links->for($f)))));
    }

    #[Test]
    public function the_articles_are_read_once_for_any_number_of_files_and_then_come_from_the_cache(): void
    {
        $this->withKnowledgeBase();
        $container = $this->app()->getContainer();
        $files = \ErnestDefoe\Depot\Model\File::query()->get();
        $fresh = fn () => new KbLinks($this->kbContainer, $container->make(ConnectionInterface::class), $container->make(Repository::class), $container->make(UrlGenerator::class));
        $container->make(Repository::class)->forget(KbLinks::CACHE_KEY);

        // One query for every file on a page, however many there are.
        $first = $fresh();
        $this->assertSame(1, $this->articleReads(fn () => $files->each(fn ($f) => $first->for($f))));
        $this->assertNotNull($first->for($files->firstWhere('slug', 'documented')));

        // The next request (a new instance) reads the cache, not the table.
        $second = $fresh();
        $this->assertSame(0, $this->articleReads(fn () => $files->each(fn ($f) => $second->for($f))));
    }
}
