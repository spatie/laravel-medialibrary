<?php

namespace Spatie\MediaLibrary\Support\UrlGenerator;

use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DefaultUrlGenerator extends BaseUrlGenerator
{
    public function getUrl(): string
    {
        $url = $this->getDisk()->url($this->getUrlEncodedPathRelativeToRoot());

        return $this->versionUrl($url);
    }

    public function getTemporaryUrl(DateTimeInterface $expiration, array $options = []): string
    {
        return $this->getDisk()->temporaryUrl($this->getPathRelativeToRoot(), $expiration, $options);
    }

    public function getBaseMediaDirectoryUrl(): string
    {
        return $this->getDisk()->url('/');
    }

    public function getPath(): string
    {
        return $this->getRootOfDisk().$this->getPathRelativeToRoot();
    }

    public function getResponsiveImagesDirectoryUrl(): string
    {
        $path = $this->pathGenerator->getPathForResponsiveImages($this->media);

        $url = $this->getResponsiveImagesDisk()->url($path);

        return Str::finish(Str::before($url, '?'), '/').(strstr($url, '?') ?: '');
    }

    public function getResponsiveImageTemporaryUrl(string $fileName, DateTimeInterface $expiration, array $options = []): string
    {
        $path = $this->pathGenerator->getPathForResponsiveImages($this->media).$fileName;

        return $this->getResponsiveImagesDisk()->temporaryUrl($path, $expiration, $options);
    }

    protected function getResponsiveImagesDisk(): Filesystem
    {
        $diskName = $this->media->conversions_disk ?: $this->media->disk;
        $responsiveImagesOnCurrentDisk = $this->conversion === null
            ? $diskName === $this->media->disk
            : (bool) $this->media->conversions_disk;

        return $responsiveImagesOnCurrentDisk ? $this->getDisk() : Storage::disk($diskName);
    }

    protected function getRootOfDisk(): string
    {
        return $this->getDisk()->path('/');
    }
}
