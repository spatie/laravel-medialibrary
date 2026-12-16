<?php

namespace Spatie\MediaLibrary\Tests\TestSupport\UrlGenerators;

use DateTimeInterface;
use Spatie\MediaLibrary\Support\UrlGenerator\BaseUrlGenerator;

class TestCdnUrlGenerator extends BaseUrlGenerator
{
    public function getUrl(): string
    {
        return "https://cdn.test/{$this->getPathRelativeToRoot()}";
    }

    public function getTemporaryUrl(DateTimeInterface $expiration, array $options = []): string
    {
        return $this->getUrl();
    }

    public function getBaseMediaDirectoryUrl(): string
    {
        return 'https://cdn.test/';
    }

    public function getPath(): string
    {
        return $this->getPathRelativeToRoot();
    }

    public function getResponsiveImagesDirectoryUrl(): string
    {
        return "https://cdn.test/{$this->pathGenerator->getPathForResponsiveImages($this->media)}";
    }
}
