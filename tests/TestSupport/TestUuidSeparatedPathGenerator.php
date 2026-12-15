<?php

namespace Spatie\MediaLibrary\Tests\TestSupport;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGenerator;

class TestUuidSeparatedPathGenerator implements PathGenerator
{
    public function getPath(Media $media): string
    {
        return "originals/{$media->id}/";
    }

    public function getPathForConversions(Media $media): string
    {
        return "conversions/{$media->uuid}/";
    }

    public function getPathForResponsiveImages(Media $media): string
    {
        return "responsive-images/{$media->uuid}/";
    }
}
