<?php

namespace ErnestDefoe\Depot\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Depot\Model\Category;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;

/**
 * What a crawler reads before JavaScript: titles, descriptions, canonical
 * addresses, the listing as HTML, structured data, and real 404s. Built only
 * from what a guest can see.
 */
class SeoTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-depot');
        $this->setting('ernestdefoe-depot.seo_title', 'Flarum 2 Extensions and Themes');
        $this->setting('ernestdefoe-depot.seo_description', 'Extensions and themes for Flarum 2.');
        $this->setting('ernestdefoe-depot.seo_category_title', '{name} for Flarum 2');
        $this->setting('ernestdefoe-depot.seo_file_title', '{title} for Flarum 2');

        $now = Carbon::now();
        $file = fn (int $id, int $category, string $title, array $extra = []) => $extra + [
            'id' => $id, 'category_id' => $category, 'user_id' => 1, 'title' => $title, 'slug' => strtolower($title),
            'tagline' => "$title tagline", 'description' => "First paragraph of $title.\n\nSecond <b>paragraph</b>.",
            'source' => 'link', 'licence' => 'MIT', 'compat' => '["2.x"]', 'approved_at' => $now, 'wants_thread' => 0, 'created_at' => $now, 'updated_at' => $now,
        ];

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Group::class => [['id' => 5, 'name_singular' => 'Staff', 'name_plural' => 'Staff']],
            'depot_categories' => [
                ['id' => 1, 'name' => 'Themes', 'slug' => 'themes', 'description' => 'Whole-forum themes.', 'position' => 0, 'file_count' => 1],
                ['id' => 2, 'name' => 'Staff only', 'slug' => 'staff', 'position' => 1, 'file_count' => 1],
                ['id' => 3, 'name' => 'Premium', 'slug' => 'premium', 'position' => 2, 'file_count' => 1],
            ],
            'depot_category_groups' => [['category_id' => 2, 'group_id' => 5]],
            'depot_files' => [
                $file(1, 1, 'Skylight'),
                $file(2, 2, 'Secretkit'),
                $file(3, 1, 'Draftpack', ['approved_at' => null, 'user_id' => 2]),
                $file(4, 3, 'Builder', ['source' => 'product', 'licence' => 'Commercial', 'price_tiers' => '[{"name":"Monthly","cents":500,"currency":"USD","interval":"month"},{"name":"Annual","cents":4900,"currency":"USD","interval":"year"}]']),
            ],
            'depot_versions' => [['id' => 1, 'file_id' => 1, 'version' => '1.2.0', 'created_at' => $now]],
        ]);
        $this->database()->table('depot_files')->where('id', 1)->update(['latest_version_id' => 1]);
    }

    private function page(string $path, ?int $as = null, array $query = []): array
    {
        $response = $this->send($this->request('GET', $path, $as ? ['authenticatedAs' => $as] : [])->withQueryParams($query));

        return [$response->getStatusCode(), (string) $response->getBody()];
    }

    private function noscript(string $html): string
    {
        preg_match('~<noscript id="flarum-content">(.*?)</noscript>~s', $html, $m);

        return $m[1] ?? '';
    }

    /** @return list<array<string, mixed>> */
    private function jsonLd(string $html): array
    {
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $m);

        return array_map(fn ($j) => json_decode($j, true), $m[1]);
    }

    private function ofType(string $html, string $type): ?array
    {
        foreach ($this->jsonLd($html) as $data) {
            if (($data['@type'] ?? null) === $type) {
                return $data;
            }
        }

        return null;
    }

    #[Test]
    public function the_index_has_its_own_title_description_canonical_and_listing(): void
    {
        [$status, $html] = $this->page('/downloads');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('<title>Flarum 2 Extensions and Themes - ', $html);
        $this->assertStringContainsString('<meta name="description" content="Extensions and themes for Flarum 2.">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="http://localhost/downloads">', $html);

        $content = $this->noscript($html);
        $this->assertStringContainsString('<h1>Flarum 2 Extensions and Themes</h1>', $content);
        $this->assertStringContainsString('href="http://localhost/downloads/f/skylight">Skylight</a>', $content);
        $this->assertStringContainsString('href="http://localhost/downloads/c/themes">Themes</a>', $content);
        // A locked category's file, an unapproved file and the locked category itself stay out.
        $this->assertStringNotContainsString('Secretkit', $content);
        $this->assertStringNotContainsString('Draftpack', $content);
        $this->assertStringNotContainsString('Staff only', $content);
    }

    #[Test]
    public function a_category_page_lists_its_files_with_breadcrumbs(): void
    {
        [$status, $html] = $this->page('/downloads/c/themes');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('<title>Themes for Flarum 2 - ', $html);
        $this->assertStringContainsString('<meta name="description" content="Whole-forum themes.">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="http://localhost/downloads/c/themes">', $html);
        $this->assertStringContainsString('Skylight', $this->noscript($html));
        $this->assertStringNotContainsString('Draftpack', $this->noscript($html));
        $this->assertSame(['Flarum 2 Extensions and Themes', 'Themes'], array_column($this->ofType($html, 'BreadcrumbList')['itemListElement'], 'name'));
    }

    #[Test]
    public function a_locked_category_is_noindex_and_empty_for_guests(): void
    {
        [$status, $html] = $this->page('/downloads/c/staff');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
        $this->assertStringNotContainsString('Secretkit', $html);
    }

    #[Test]
    public function a_file_page_has_software_structured_data_and_its_description(): void
    {
        [$status, $html] = $this->page('/downloads/f/skylight');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('<title>Skylight for Flarum 2 - ', $html);
        $this->assertStringContainsString('<link rel="canonical" href="http://localhost/downloads/f/skylight">', $html);
        $this->assertStringContainsString('<meta name="description" content="Skylight tagline">', $html);

        $content = $this->noscript($html);
        $this->assertStringContainsString('<p>First paragraph of Skylight.</p>', $content);
        // Text, never markup.
        $this->assertStringContainsString('Second &lt;b&gt;paragraph&lt;/b&gt;.', $content);

        $app = $this->ofType($html, 'SoftwareApplication');
        $this->assertSame('Skylight', $app['name']);
        $this->assertSame('1.2.0', $app['softwareVersion']);
        $this->assertSame('Flarum 2.x', $app['operatingSystem']);
        $this->assertSame(['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD', 'url' => 'http://localhost/downloads/f/skylight'], $app['offers']);
        $this->assertSame('https://opensource.org/licenses/MIT', $app['license']);
        $this->assertArrayNotHasKey('aggregateRating', $app);
        $this->assertSame(['Flarum 2 Extensions and Themes', 'Themes', 'Skylight'], array_column($this->ofType($html, 'BreadcrumbList')['itemListElement'], 'name'));
    }

    #[Test]
    public function a_product_offers_each_tier_with_how_often_it_bills(): void
    {
        [, $html] = $this->page('/downloads/f/builder');

        $url = 'http://localhost/downloads/f/builder';
        $this->assertSame([
            ['@type' => 'Offer', 'name' => 'Monthly', 'price' => '5.00', 'priceCurrency' => 'USD', 'priceSpecification' => ['@type' => 'UnitPriceSpecification', 'price' => '5.00', 'priceCurrency' => 'USD', 'billingDuration' => 'P1M'], 'url' => $url],
            ['@type' => 'Offer', 'name' => 'Annual', 'price' => '49.00', 'priceCurrency' => 'USD', 'priceSpecification' => ['@type' => 'UnitPriceSpecification', 'price' => '49.00', 'priceCurrency' => 'USD', 'billingDuration' => 'P1Y'], 'url' => $url],
        ], $this->ofType($html, 'SoftwareApplication')['offers']);
        $this->assertArrayNotHasKey('license', $this->ofType($html, 'SoftwareApplication'));
    }

    #[Test]
    public function a_one_off_tier_is_a_plain_offer_with_no_billing_period(): void
    {
        $this->database()->table('depot_files')->where('id', 4)->update(['price_tiers' => '[{"name":"Lifetime","cents":9900,"currency":"usd","interval":null}]']);

        [, $html] = $this->page('/downloads/f/builder');

        $this->assertSame([['@type' => 'Offer', 'name' => 'Lifetime', 'price' => '99.00', 'priceCurrency' => 'USD', 'url' => 'http://localhost/downloads/f/builder']], $this->ofType($html, 'SoftwareApplication')['offers']);
    }

    #[Test]
    public function missing_pages_are_real_404s(): void
    {
        $this->assertSame(404, $this->page('/downloads/f/nothing-here')[0]);
        $this->assertSame(404, $this->page('/downloads/c/nothing-here')[0]);
    }

    #[Test]
    public function a_file_guests_cannot_open_is_a_404_for_them_and_noindex_for_its_uploader(): void
    {
        $this->assertSame(404, $this->page('/downloads/f/draftpack')[0]);
        $this->assertSame(404, $this->page('/downloads/f/secretkit')[0]);

        [$status, $html] = $this->page('/downloads/f/draftpack', 2);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
        $this->assertStringNotContainsString('First paragraph of Draftpack', $html);
    }

    #[Test]
    public function member_filters_are_noindex(): void
    {
        [, $html] = $this->page('/downloads', 2, ['filter' => 'mine']);

        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
    }

    #[Test]
    public function a_long_name_drops_the_title_pattern(): void
    {
        $this->database()->table('depot_files')->where('id', 1)->update(['title' => 'A theme with a name long enough to overflow results']);

        [, $html] = $this->page('/downloads/f/skylight');

        $this->assertStringContainsString('<title>A theme with a name long enough to overflow results - ', $html);
    }

    #[Test]
    public function the_index_costs_the_same_queries_with_one_file_or_twenty(): void
    {
        $count = function () {
            foreach (['all' => null, 'locked' => []] as $property => $empty) {
                (new \ReflectionProperty(Category::class, $property))->setValue(null, $empty);
            }
            $db = $this->app()->getContainer()->make(ConnectionInterface::class);
            $db->flushQueryLog();
            $db->enableQueryLog();
            $this->page('/downloads');
            // Core's CollectGarbage middleware deletes expired tokens on a random 2% of
            // requests (four DELETEs): not this page's to count.
            $n = count(array_filter($db->getQueryLog(), fn ($q) => ! preg_match('/^delete from ["`]?\w*(access|email|password|registration)_tokens["`]? /', $q['query'])));
            $db->disableQueryLog();

            return $n;
        };

        // The first renders also write core's asset revisions and load permissions once.
        $count();
        $count();
        $few = $count();

        $db = $this->app()->getContainer()->make(ConnectionInterface::class);
        foreach (range(10, 29) as $id) {
            $db->table('depot_files')->insert(['id' => $id, 'category_id' => 1, 'user_id' => 1, 'title' => "Extra $id", 'slug' => "extra-$id", 'source' => 'link', 'approved_at' => Carbon::now(), 'wants_thread' => 0]);
        }

        $this->assertSame($few, $count());
    }

    #[Test]
    public function the_sitemap_resources_list_open_categories_and_guest_files(): void
    {
        $this->extension('fof-sitemap', 'ernestdefoe-depot');
        $container = $this->app()->getContainer();
        \FoF\Sitemap\Resources\Resource::setUrlGenerator($container->make(\Flarum\Http\UrlGenerator::class));

        $urls = [];
        foreach ([new \ErnestDefoe\Depot\Sitemap\Categories(), new \ErnestDefoe\Depot\Sitemap\Files()] as $resource) {
            $this->assertTrue($resource->enabled());
            $query = $resource->query();
            foreach ($query instanceof \Illuminate\Support\Collection ? $query : $query->get() as $model) {
                $urls[] = $resource->url($model);
            }
        }

        sort($urls);
        $this->assertSame([
            'http://localhost/downloads/c/premium',
            'http://localhost/downloads/c/themes',
            'http://localhost/downloads/f/builder',
            'http://localhost/downloads/f/skylight',
        ], $urls);
    }
}
