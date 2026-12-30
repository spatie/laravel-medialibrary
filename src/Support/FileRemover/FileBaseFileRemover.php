<?php

namespace Spatie\MediaLibrary\Support\FileRemover;

use Spatie\MediaLibrary\MediaCollections\Models\Media;

class FileBaseFileRemover extends DefaultFileRemover
{
    public function removeAllFiles(Media $media): void
    {
        $this->removeUnusedFiles($media, $media->disk, [
            $this->mediaFileSystem->getMediaDirectory($media).$media->file_name,
        ]);

        $this->removeConvertedImages($media);
    }

    public function removeConvertedImages(Media $media): void
    {
        $disk = $media->conversions_disk ?: $media->disk;

        collect($media->getMediaConversionNames())->each(function ($conversionName) use ($media, $disk) {
            $this->removeUnusedFiles($media, $disk, [
                $media->getPathRelativeToRoot($conversionName),
                ...$this->mediaFileSystem->getResponsiveImagePaths($media, $conversionName),
            ]);
        });
    }

    /** @param  array<int, string>  $paths */
    protected function removeUnusedFiles(Media $media, string $disk, array $paths): void
    {
        foreach ($this->rejectPathsInUse($media, $disk, $paths) as $path) {
            $this->removeFile($path, $disk);
        }
    }

    public function removeFile(string $path, string $disk): void
    {
        $this->filesystem->disk($disk)->delete($path);
    }
}
