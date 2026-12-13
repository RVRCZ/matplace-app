<?php

namespace App\Console\Commands;

use App\Domain\Catalog\TileImages;
use App\Models\CatalogModel;
use Illuminate\Console\Command;

class CatalogTileImages extends Command
{
    protected $signature = 'catalog:tile-images';

    protected $description = 'Prepare missing responsive thumbnails for local catalogue pictures';

    public function handle(): int
    {
        $count = 0;
        $models = CatalogModel::shown()->whereNotNull('thumbnail_path')->select(['id', 'thumbnail_path']);
        foreach ($models->lazyById(250) as $model) {
            $count += TileImages::make($model->thumbnail_path);
        }
        $this->info("Created {$count} thumbnails.");

        return self::SUCCESS;
    }
}
