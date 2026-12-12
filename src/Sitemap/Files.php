<?php

namespace ErnestDefoe\Depot\Sitemap;

use Carbon\Carbon;
use ErnestDefoe\Depot\Model\File;
use Flarum\User\Guest;
use FoF\Sitemap\Resources\Resource;
use FoF\Sitemap\Sitemap\Frequency;
use Illuminate\Database\Eloquent\Builder;

/** Every approved file a guest may open (fof/sitemap, when it is enabled). */
class Files extends Resource
{
    /** @return Builder<File> */
    public function query(): Builder
    {
        return File::query()->visibleTo(new Guest())->whereNotNull('approved_at')->select(['id', 'slug', 'updated_at', 'released_at']);
    }

    /** @param File $model */
    public function url($model): string
    {
        return $this->generateRouteUrl('depot.file', ['slug' => $model->slug]);
    }

    /** @param File $model */
    public function lastModifiedAt($model): Carbon
    {
        return Carbon::parse(max((string) $model->updated_at, (string) $model->released_at) ?: 'now');
    }

    public function priority(): float
    {
        return 0.8;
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
