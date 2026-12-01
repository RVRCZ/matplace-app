<?php

namespace App\Engines\DTO;

final class GenerationOptions
{
    public function __construct(
        public readonly string $quality = 'draft',   // draft = fast/cheap preview, refined = slower
        public readonly ?float $targetSizeMm = null, // hint for scaling the result
        public readonly string $outputFormat = 'stl',
        public readonly ?string $geometryQuality = null,   // standard | detailed; null = what the generator is configured for
        public readonly ?bool $texture = null,             // false = geometry only, whatever is configured (the faceted look); null = as configured
    ) {}
}
