<?php

namespace ErnestDefoe\Depot\Sitemap;

use ErnestDefoe\Depot\Model\Category;
use Flarum\User\Guest;
use FoF\Sitemap\Resources\Resource;
use FoF\Sitemap\Sitemap\Frequency;
use Illuminate\Support\Collection;

/** Every category a guest may open (fof/sitemap, when it is enabled). */
class Categories extends Resource
{
    public function query(): Collection
    {
        $locked = Category::lockedFor(new Guest());

        return Category::tree()->reject(fn (Category $c) => in_array((int) $c->id, $locked, true))->values();
    }

    /** @param Category $model */
    public function url($model): string
    {
        return $this->generateRouteUrl('depot.category', ['slug' => $model->slug]);
    }

    public function priority(): float
    {
        return 0.7;
    }

    public function frequency(): string
    {
        return Frequency::WEEKLY;
    }

    public function enabled(): bool
    {
        return (new Guest())->hasPermission('depot.view');
    }
}
