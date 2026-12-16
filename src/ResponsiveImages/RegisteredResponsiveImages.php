<?php

namespace Spatie\MediaLibrary\ResponsiveImages;

use Closure;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class RegisteredResponsiveImages
{
    public Collection $files;

    public string $generatedFor;

    public function __construct(protected Media $media, string $conversionName = '')
    {
        $this->generatedFor = $conversionName === ''
            ? 'media_library_original'
            : $conversionName;

        $this->files = collect($media->responsive_images[$this->generatedFor]['urls'] ?? [])
            ->map(fn (string $fileName) => new ResponsiveImage($fileName, $media))
            ->filter(fn (ResponsiveImage $responsiveImage) => $responsiveImage->generatedFor() === $this->generatedFor);
    }

    public function getUrls(): array
    {
        return $this->files
            ->map(fn (ResponsiveImage $responsiveImage) => $responsiveImage->url())
            ->values()
            ->toArray();
    }

    public function getTemporaryUrls(DateTimeInterface $expiration, array $options = []): array
    {
        return $this->files
            ->map(fn (ResponsiveImage $responsiveImage) => $responsiveImage->temporaryUrl($expiration, $options))
            ->values()
            ->toArray();
    }

    public function getFilenames(): array
    {
        return $this->files->pluck('fileName')->toArray();
    }

    public function getSrcset(): string
    {
        return $this->buildSrcset(fn (ResponsiveImage $responsiveImage) => $responsiveImage->url());
    }

    public function getTemporarySrcset(DateTimeInterface $expiration, array $options = []): string
    {
        return $this->buildSrcset(fn (ResponsiveImage $responsiveImage) => $responsiveImage->temporaryUrl($expiration, $options));
    }

    protected function buildSrcset(Closure $getUrl): string
    {
        $filesSrcset = $this->files
            ->map(fn (ResponsiveImage $responsiveImage) => "{$getUrl($responsiveImage)} {$responsiveImage->width()}w")
            ->implode(', ');

        $shouldAddPlaceholderSvg = config('media-library.responsive_images.use_tiny_placeholders')
            && $this->getPlaceholderSvg();

        if ($shouldAddPlaceholderSvg) {
            $filesSrcset .= ', '.$this->getPlaceholderSvg().' 32w';
        }

        return $filesSrcset;
    }

    public function getPlaceholderSvg(): ?string
    {
        return $this->media->responsive_images[$this->generatedFor]['base64svg'] ?? null;
    }

    public function delete(): void
    {
        $this->files->each->delete();

        $responsiveImages = $this->media->responsive_images;

        unset($responsiveImages[$this->generatedFor]);

        $this->media->responsive_images = $responsiveImages;

        $this->media->save();
    }
}
