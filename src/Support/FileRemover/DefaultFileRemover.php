<?php

namespace Spatie\MediaLibrary\Support\FileRemover;

use Exception;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\FileNamer\FileNamer;
use Spatie\MediaLibrary\Support\PathGenerator\DefaultPathGenerator;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

class DefaultFileRemover implements FileRemover
{
    /** @var array<int|string, Collection<int, Media>> */
    protected array $mediaSharingFiles = [];

    public function __construct(protected Filesystem $mediaFileSystem, protected Factory $filesystem) {}

    public function removeAllFiles(Media $media): void
    {

        if ($media->conversions_disk && $media->disk !== $media->conversions_disk) {
            $this->removeFromConversionsDirectory($media, $media->conversions_disk);
            $this->removeFromResponsiveImagesDirectory($media, $media->conversions_disk);
            $this->removeFromMediaDirectory($media, $media->conversions_disk);
        }

        $this->removeFromConversionsDirectory($media, $media->disk);
        $this->removeFromResponsiveImagesDirectory($media, $media->disk);
        $this->removeFromMediaDirectory($media, $media->disk);
    }

    public function removeFromMediaDirectory(Media $media, string $disk): void
    {
        $mediaDirectory = $this->mediaFileSystem->getMediaDirectory($media);

        collect([$mediaDirectory])
            ->each(function (string $directory) use ($media, $disk) {
                try {
                    $allFilePaths = $this->filesystem->disk($disk)->allFiles($directory);
                    $imagePaths = array_filter(
                        $allFilePaths,
                        static fn (string $path) => Str::afterLast($path, '/') === $media->file_name
                    );
                    foreach ($this->rejectPathsInUse($media, $disk, $imagePaths) as $imagePath) {
                        $this->filesystem->disk($disk)->delete($imagePath);
                    }

                    if (! $this->filesystem->disk($disk)->allFiles($directory)) {
                        $this->filesystem->disk($disk)->deleteDirectory($directory);
                    }
                } catch (Exception $exception) {
                    report($exception);
                }
            });

    }

    public function removeFromConversionsDirectory(Media $media, string $disk): void
    {
        $conversionsDirectory = $this->mediaFileSystem->getMediaDirectory($media, 'conversions');

        collect([$conversionsDirectory])
            ->each(function (string $directory) use ($media, $disk) {
                try {
                    $allFilePaths = $this->filesystem->disk($disk)->allFiles($directory);
                    $conversions = $media->getMediaConversionNames() ?: [];
                    $conversionsFilePaths = array_map(
                        static fn (string $conversion) => $media->getPathRelativeToRoot($conversion),
                        $conversions,
                    );
                    $imagePaths = array_intersect($allFilePaths, $conversionsFilePaths);
                    foreach ($this->rejectPathsInUse($media, $disk, $imagePaths) as $imagePath) {
                        $this->filesystem->disk($disk)->delete($imagePath);
                    }

                    if (! $this->filesystem->disk($disk)->allFiles($directory)) {
                        $this->filesystem->disk($disk)->deleteDirectory($directory);
                    }
                } catch (Exception $exception) {
                    report($exception);
                }
            });
    }

    public function removeFromResponsiveImagesDirectory(Media $media, string $disk): void
    {
        $responsiveImagesDirectory = $this->mediaFileSystem->getMediaDirectory($media, 'responsiveImages');
        $mediaRoot = PathGeneratorFactory::create($media)->getPathForResponsiveImages($media);
        /** @var FileNamer $fileNamer */
        $fileNamer = app(config('media-library.file_namer'));
        $mediaFilename = $fileNamer->responsiveFileName($media->file_name);

        collect([$responsiveImagesDirectory])
            ->unique()
            ->each(function (string $directory) use ($media, $disk, $mediaRoot, $mediaFilename) {
                try {
                    $allFilePaths = $this->filesystem->disk($disk)->allFiles($directory);

                    $conversions = $media->getMediaConversionNames() ?: [];
                    $responsiveImagesFilePaths = collect($conversions)
                        ->flatMap(static fn (string $conversion) => $media->responsiveImages($conversion)->getFilenames())
                        ->map(static fn (string $imagePath) => $mediaRoot.$imagePath)
                        ->toArray();

                    $imagePaths = array_merge(
                        array_intersect($allFilePaths, $responsiveImagesFilePaths),
                        array_filter(
                            $allFilePaths,
                            static fn (string $path) => Str::startsWith($path, $mediaRoot.$mediaFilename.'___media_library_original_'),
                        ),
                    );

                    foreach ($this->rejectPathsInUse($media, $disk, $imagePaths) as $imagePath) {
                        $this->filesystem->disk($disk)->delete($imagePath);
                    }

                    if (! $this->filesystem->disk($disk)->allFiles($directory)) {
                        $this->filesystem->disk($disk)->deleteDirectory($directory);
                    }
                } catch (Exception $exception) {
                    report($exception);
                }
            });
    }

    public function removeResponsiveImages(Media $media, string $conversionName): void
    {
        $responsiveImagesDirectory = $this->mediaFileSystem->getResponsiveImagesDirectory($media);

        $disk = $this->filesystem->disk($media->conversions_disk ?: $media->disk);

        $allFilePaths = $disk->allFiles($responsiveImagesDirectory);

        $responsiveImagePaths = array_filter(
            $allFilePaths,
            fn (string $path) => Str::contains($path, $conversionName)
        );

        $disk->delete($responsiveImagePaths);
    }

    public function removeFile(string $path, string $disk): void
    {
        $this->filesystem->disk($disk)->delete($path);
    }

    /**
     * Media items stored in a shared directory can point to the same files.
     *
     * @param  array<int, string>  $paths
     * @return array<int, string>
     */
    protected function rejectPathsInUse(Media $media, string $disk, array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        $pathsInUse = $this->getMediaSharingFiles($media)
            ->flatMap(fn (Media $otherMedia) => $this->getPathsOnDisk($otherMedia, $disk))
            ->flip();

        return array_values(array_filter(
            $paths,
            static fn (string $path) => ! $pathsInUse->has(ltrim($path, '/')),
        ));
    }

    /** @return Collection<int, Media> */
    protected function getMediaSharingFiles(Media $media): Collection
    {
        return $this->mediaSharingFiles[$media->getKey()] ??= $this->findMediaSharingFiles($media);
    }

    /** @return Collection<int, Media> */
    protected function findMediaSharingFiles(Media $media): Collection
    {
        // The default path generator gives every media item its own directory
        if (PathGeneratorFactory::create($media)::class === DefaultPathGenerator::class) {
            return collect();
        }

        $directories = $this->getDirectories($media);

        // `test.jpg` and `test.png` can both have a `test-thumb.jpg` conversion, so ignore the extension
        $baseName = pathinfo($media->file_name, PATHINFO_FILENAME);

        return $media->newQueryWithoutScopes()
            ->whereKeyNot($media->getKey())
            ->where(fn ($query) => $query
                ->whereIn('file_name', [$media->file_name, $baseName])
                ->orWhere('file_name', 'like', "{$baseName}.%"))
            ->lazyById()
            ->filter(fn (Media $otherMedia) => collect($this->getDirectories($otherMedia))
                ->contains(fn (string $directory, string $type) => str_starts_with($directory, $directories[$type])))
            ->values()
            ->collect();
    }

    /** @return array<string, string> */
    protected function getDirectories(Media $media): array
    {
        $pathGenerator = PathGeneratorFactory::create($media);

        return array_map(static fn (string $directory) => ltrim($directory, '/'), [
            'original' => $pathGenerator->getPath($media),
            'conversions' => $pathGenerator->getPathForConversions($media),
            'responsiveImages' => $pathGenerator->getPathForResponsiveImages($media),
        ]);
    }

    /** @return array<int, string> */
    protected function getPathsOnDisk(Media $media, string $disk): array
    {
        $directories = $this->getDirectories($media);

        $paths = [];

        if ($media->disk === $disk) {
            $paths[] = $directories['original'].$media->file_name;
        }

        if (($media->conversions_disk ?: $media->disk) === $disk) {
            foreach (ConversionCollection::createForMedia($media)->getConversions($media->collection_name) as $conversion) {
                $paths[] = ltrim($media->getPathRelativeToRoot($conversion->getName()), '/');
            }

            foreach (array_keys($media->responsive_images ?? []) as $generatedFor) {
                foreach ($media->responsiveImages($generatedFor)->getFilenames() as $fileName) {
                    $paths[] = $directories['responsiveImages'].$fileName;
                }
            }
        }

        return $paths;
    }
}
