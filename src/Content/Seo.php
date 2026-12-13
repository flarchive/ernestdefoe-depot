<?php

namespace ErnestDefoe\Depot\Content;

use ErnestDefoe\Depot\Model\Category;
use ErnestDefoe\Depot\Model\File;
use ErnestDefoe\Depot\Storage\Store;
use Flarum\Frontend\Document;
use Flarum\Http\Exception\RouteNotFoundException;
use Flarum\Http\RequestUtil;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Guest;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a search engine reads on the downloads pages before any JavaScript:
 * the title, description and canonical address, the listing or the file as
 * plain HTML, structured data, and the link card.
 *
 * Built only from what a guest may see. A page a guest can't see (a member's
 * unapproved file, a locked category) gets no content and is marked noindex;
 * an address that leads nowhere is a real 404, not an empty page.
 */
class Seo
{
    /** Tags this class writes. Earlier copies (an SEO extension's generic guess) are removed first: crawlers take the first. */
    private const OWNED = ['og:type', 'og:title', 'og:description', 'og:image', 'twitter:card', 'twitter:title', 'twitter:description', 'twitter:image'];

    public function __construct(
        private Store $store,
        private SettingsRepositoryInterface $settings,
        private UrlGenerator $url,
        private TranslatorInterface $translator,
        private Factory $view,
        private KbLinks $kb,
    ) {
    }

    public function __invoke(Document $document, ServerRequestInterface $request): void
    {
        $params = $request->getQueryParams();

        match ($request->getAttribute('routeName')) {
            'depot.index' => $this->index($document, $params),
            'depot.category' => $this->category($document, $request, (string) ($params['slug'] ?? '')),
            'depot.file' => $this->file($document, $request, (string) ($params['slug'] ?? '')),
            default => null,
        };
    }

    /** The index: one query for the files, the category tree is already cached. */
    private function index(Document $document, array $params): void
    {
        // The member filters (mine, watching, queue) are personal pages.
        if (! empty($params['filter'])) {
            $document->meta['robots'] = 'noindex';

            return;
        }

        $document->title = $this->setting('seo_title') ?: $this->translator->trans('ernestdefoe-depot.forum.title');
        $document->canonicalUrl = $this->route('depot.index');
        $this->describe($document, $this->setting('seo_description'));

        if (! $this->guestCanView()) {
            return;
        }

        $files = $this->guestFiles()->get(['id', 'slug', 'title', 'tagline', 'category_id']);
        $document->content = $this->view->make('ernestdefoe-depot::frontend.listing', [
            'heading' => $document->title,
            'intro' => $this->setting('seo_description'),
            'categories' => $this->openCategories()->whereNull('parent_id'),
            'files' => $files,
            'url' => fn (string $route, array $p = []) => $this->route($route, $p),
        ])->render();
    }

    private function category(Document $document, ServerRequestInterface $request, string $slug): void
    {
        $category = Category::tree()->firstWhere('slug', $slug);
        if (! $category) {
            throw new RouteNotFoundException();
        }

        $parent = $category->parent_id ? Category::tree()->firstWhere('id', $category->parent_id) : null;
        $document->title = $this->fill($this->setting('seo_category_title') ?: '{name}', ['name' => $category->name]);
        $document->canonicalUrl = $this->route('depot.category', ['slug' => $category->slug]);
        $this->describe($document, $category->description ?: $parent?->description);

        if (! $this->guestCanView() || in_array((int) $category->id, Category::lockedFor(new Guest()), true)) {
            $document->meta['robots'] = 'noindex';

            return;
        }

        $files = $this->guestFiles()->whereIn('category_id', $category->withChildren())->get(['id', 'slug', 'title', 'tagline', 'category_id']);
        $document->content = $this->view->make('ernestdefoe-depot::frontend.listing', [
            'heading' => $document->title,
            'intro' => $category->description,
            'categories' => $this->openCategories()->where('parent_id', $category->id),
            'files' => $files,
            'url' => fn (string $route, array $p = []) => $this->route($route, $p),
        ])->render();

        $crumbs = [[$this->indexTitle(), $this->route('depot.index')]];
        if ($parent) {
            $crumbs[] = [$parent->name, $this->route('depot.category', ['slug' => $parent->slug])];
        }
        $crumbs[] = [$category->name, $document->canonicalUrl];
        $this->jsonLd($document, $this->breadcrumbs($crumbs));
    }

    private function file(Document $document, ServerRequestInterface $request, string $slug): void
    {
        // Anyone who may open the file (its uploader, a moderator) gets the
        // page; everyone else gets the 404 a missing file would.
        $actor = RequestUtil::getActor($request);
        if (! File::query()->visibleTo($actor)->where('slug', $slug)->exists()) {
            throw new RouteNotFoundException();
        }

        $file = $this->guestCanView()
            ? $this->guestFiles()->with(['screenshots', 'latest', 'category'])->where('slug', $slug)->first()
            : null;
        if (! $file) {
            $document->meta['robots'] = 'noindex';

            return;
        }

        $url = $this->route('depot.file', ['slug' => $file->slug]);
        $description = $this->cut((string) ($file->tagline ?: $file->description));
        $shot = $file->screenshots->first();
        $image = $shot ? $this->store->screenshotUrl($shot->path) : null;

        $document->title = $this->fileTitle($file);
        $document->canonicalUrl = $url;
        $this->describe($document, $description);
        $this->linkCard($document, [
            'og:type' => 'website',
            'og:title' => $file->title.($file->latest ? ' '.$file->latest->version : ''),
            'og:description' => $description,
            'og:image' => $image,
            'twitter:card' => $image ? 'summary_large_image' : 'summary',
            'twitter:title' => $file->title,
            'twitter:description' => $description,
            'twitter:image' => $image,
        ]);

        $docs = $this->kb->for($file);
        $document->content = $this->view->make('ernestdefoe-depot::frontend.file', [
            'file' => $file,
            'paragraphs' => preg_split('/(?:\r?\n){2,}/', trim((string) $file->description)) ?: [],
            'install' => $file->package ? 'composer require '.$file->package : null,
            'docs' => $docs,
            'docsLabel' => $this->translator->trans('ernestdefoe-depot.forum.file.documentation'),
            'category' => $file->category,
            'url' => fn (string $route, array $p = []) => $this->route($route, $p),
        ])->render();

        $crumbs = [[$this->indexTitle(), $this->route('depot.index')]];
        if ($file->category) {
            $crumbs[] = [$file->category->name, $this->route('depot.category', ['slug' => $file->category->slug])];
        }
        $crumbs[] = [$file->title, $url];

        $this->jsonLd($document, $this->software($file, $url, $description, $image, $docs));
        $this->jsonLd($document, $this->breadcrumbs($crumbs));
    }

    /** @return array<string, mixed> */
    private function software(File $file, string $url, string $description, ?string $image, ?string $docs = null): array
    {
        $compat = array_values(array_filter((array) $file->compat));
        $system = $file->game ? trim($file->game.' '.($compat[0] ?? '')) : ($compat ? 'Flarum '.$compat[0] : null);

        $tiers = $file->isProduct() ? array_values(array_filter((array) $file->price_tiers, fn ($t) => is_array($t) && isset($t['cents']))) : [];
        usort($tiers, fn ($a, $b) => (int) $a['cents'] <=> (int) $b['cents']);
        // One Offer per tier, so a subscription never reads as a one-off price:
        // a tier that renews says how often through its price specification.
        $offer = $tiers
            ? array_map(fn (array $t) => $this->offer($t, $url), $tiers)
            : ($file->isProduct() ? null : ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD', 'url' => $url]);

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'SoftwareApplication',
            'name' => $file->title,
            'description' => $description ?: null,
            'url' => $url,
            'image' => $image,
            'applicationCategory' => 'WebApplication',
            'operatingSystem' => $system,
            'softwareVersion' => $file->latest?->version,
            'license' => $file->licence === 'MIT' ? 'https://opensource.org/licenses/MIT' : null,
            'offers' => $offer,
            'softwareHelp' => $docs ? ['@type' => 'CreativeWork', 'url' => $docs] : null,
            'aggregateRating' => $file->rating_count > 0 ? [
                '@type' => 'AggregateRating',
                'ratingValue' => round($file->rating_sum / $file->rating_count, 1),
                'ratingCount' => $file->rating_count,
                'bestRating' => 5,
                'worstRating' => 1,
            ] : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * @param array{name?: mixed, cents: mixed, currency?: mixed, interval?: mixed} $tier
     * @return array<string, mixed>
     */
    private function offer(array $tier, string $url): array
    {
        $price = number_format(((int) $tier['cents']) / 100, 2, '.', '');
        $currency = strtoupper((string) ($tier['currency'] ?? 'USD'));
        $period = ['month' => 'P1M', 'year' => 'P1Y'][$tier['interval'] ?? ''] ?? null;

        return array_filter([
            '@type' => 'Offer',
            'name' => isset($tier['name']) && $tier['name'] !== '' ? (string) $tier['name'] : null,
            'price' => $price,
            'priceCurrency' => $currency,
            'priceSpecification' => $period ? [
                '@type' => 'UnitPriceSpecification',
                'price' => $price,
                'priceCurrency' => $currency,
                'billingDuration' => $period,
            ] : null,
            'url' => $url,
        ], fn ($v) => $v !== null);
    }

    /** @param list<array{0: string, 1: string}> $crumbs */
    private function breadcrumbs(array $crumbs): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn ($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => $c[1]], $crumbs, array_keys($crumbs)),
        ];
    }

    private function jsonLd(Document $document, array $data): void
    {
        $document->head[] = '<script type="application/ld+json">'.json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP).'</script>';
    }

    /** @param array<string, string|null> $tags */
    private function linkCard(Document $document, array $tags): void
    {
        $document->head = array_values(array_filter($document->head, function ($entry) {
            if (! is_string($entry)) {
                return true;
            }
            foreach (self::OWNED as $name) {
                if (str_contains($entry, 'property="'.$name.'"') || str_contains($entry, 'name="'.$name.'"')) {
                    return false;
                }
            }

            return true;
        }));

        foreach ($tags as $name => $value) {
            if ($value !== null && $value !== '') {
                $document->head[] = sprintf('<meta %s="%s" content="%s">', str_starts_with($name, 'og:') ? 'property' : 'name', $name, e($value));
            }
        }
    }

    private function describe(Document $document, ?string $text): void
    {
        $text = $this->cut((string) $text);
        if ($text !== '') {
            $document->meta['description'] = $text;
        }
    }

    /** Whole words, at most 155 characters: the length a result snippet shows. */
    private function cut(string $text): string
    {
        $text = trim(preg_replace('~\s+~u', ' ', $text) ?? '');
        if (mb_strlen($text) <= 155) {
            return $text;
        }
        $cut = mb_substr($text, 0, 154);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space > 100 ? mb_substr($cut, 0, $space) : $cut, ' ,;:-').'…';
    }

    private function fileTitle(File $file): string
    {
        $title = $this->fill($this->setting('seo_file_title') ?: '{title}', ['title' => $file->title, 'category' => $file->category->name ?? '']);

        // A long product name plus the pattern is cut off in results: the name alone reads better.
        return mb_strlen($title) > 60 ? $file->title : $title;
    }

    private function indexTitle(): string
    {
        return $this->setting('seo_title') ?: $this->translator->trans('ernestdefoe-depot.forum.title');
    }

    /** @param array<string, string> $values */
    private function fill(string $pattern, array $values): string
    {
        return trim(strtr($pattern, array_combine(array_map(fn ($k) => '{'.$k.'}', array_keys($values)), array_values($values))));
    }

    /**
     * Approved files a guest may open, by title.
     *
     * @return Builder<File>
     */
    private function guestFiles(): Builder
    {
        return File::query()->visibleTo(new Guest())->whereNotNull('approved_at')->orderBy('title');
    }

    /** @return Collection<int, Category> */
    private function openCategories(): Collection
    {
        $locked = Category::lockedFor(new Guest());

        return Category::tree()->reject(fn (Category $c) => in_array((int) $c->id, $locked, true))->values();
    }

    private function guestCanView(): bool
    {
        return (new Guest())->hasPermission('depot.view');
    }

    private function setting(string $key): string
    {
        return trim((string) $this->settings->get('ernestdefoe-depot.'.$key));
    }

    private function route(string $name, array $parameters = []): string
    {
        return $this->url->to('forum')->route($name, $parameters);
    }
}
