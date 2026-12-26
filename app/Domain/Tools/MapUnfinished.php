<?php

namespace App\Domain\Tools;

/**
 * A composition of many tiles that has used its share of the queue (config maps.chunk_seconds): what is done is kept on
 * disk beside the file and the next job goes on from there (BuildMap). No failure.
 */
final class MapUnfinished extends \RuntimeException
{
    public function __construct(public readonly int $tiles, public readonly int $done)
    {
        parent::__construct($done.' of '.$tiles.' tiles');
    }
}
