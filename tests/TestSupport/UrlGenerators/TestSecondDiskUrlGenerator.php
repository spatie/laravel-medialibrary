<?php

namespace Spatie\MediaLibrary\Tests\TestSupport\UrlGenerators;

use Spatie\MediaLibrary\Support\UrlGenerator\DefaultUrlGenerator;

class TestSecondDiskUrlGenerator extends DefaultUrlGenerator
{
    protected function getDiskName(): string
    {
        return 'secondMediaDisk';
    }
}
