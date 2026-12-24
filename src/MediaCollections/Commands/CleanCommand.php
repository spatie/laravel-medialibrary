<?php

namespace Spatie\MediaLibrary\MediaCollections\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Exceptions\DiskDoesNotExist;
use Spatie\MediaLibrary\MediaCollections\MediaRepository;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\ResponsiveImages\RegisteredResponsiveImages;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

class CleanCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'media-library:clean {modelType?} {collectionName?} {disk?}
    {--dry-run : List files that will be removed without removing them},
    {--force : Force the operation to run when in production},
    {--rate-limit= : Limit the number of requests per second},
    {--delete-orphaned : Delete orphaned media items},
    {--skip-conversions : Do not remove deprecated conversions}';

    protected $description = 'Clean deprecated conversions and files without related model';

    protected MediaRepository $mediaRepository;

    protected FileManipulator $fileManipulator;

    protected Factory $fileSystem;

    protected bool $isDryRun = false;

    protected int $rateLimit = 0;

    public function handle(
        MediaRepository $mediaRepository,
        FileManipulator $fileManipulator,
        Factory $fileSystem,
    ): void {
        $this->mediaRepository = $mediaRepository;
        $this->fileManipulator = $fileManipulator;
        $this->fileSystem = $fileSystem;

        if (! $this->confirmToProceed()) {
            return;
        }

        $this->isDryRun = $this->option('dry-run');
        $this->rateLimit = (int) $this->option('rate-limit');

        if ($this->option('delete-orphaned')) {
            $this->deleteOrphanedMediaItems();
        }

        if (! $this->option('skip-conversions')) {
            $this->deleteFilesGeneratedForDeprecatedConversions();
        }

        $this->deleteOrphanedDirectories();

        $this->info('All done!');
    }

    /** @return LazyCollection<int, Media> */
    public function getMediaItems(): LazyCollection
    {
        $modelType = $this->argument('modelType');
        $collectionName = $this->argument('collectionName');

        if (is_string($modelType) && is_string($collectionName)) {
            return $this->mediaRepository->getByModelTypeAndCollectionName(
                $modelType,
                $collectionName
            );
        }

        if (is_string($modelType)) {
            return $this->mediaRepository->getByModelType($modelType);
        }

        if (is_string($collectionName)) {
            return $this->mediaRepository->getByCollectionName($collectionName);
        }

        return $this->mediaRepository->all();
    }

    protected function deleteOrphanedMediaItems(): void
    {
        $this->getOrphanedMediaItems()->each(function (Media $media): void {
            if ($this->isDryRun) {
                $this->info("Orphaned Media[id={$media->id}] found");

                return;
            }

            $media->delete();

            if ($this->rateLimit) {
                usleep((1 / $this->rateLimit) * 1_000_000);
            }

            $this->info("Orphaned Media[id={$media->id}] has been removed");
        });
    }

    /** @return LazyCollection<int, Media> */
    protected function getOrphanedMediaItems(): LazyCollection
    {
        $collectionName = $this->argument('collectionName');

        if (is_string($collectionName)) {
            return $this->mediaRepository->getOrphansByCollectionName($collectionName);
        }

        return $this->mediaRepository->getOrphans();
    }

    protected function deleteFilesGeneratedForDeprecatedConversions(): void
    {
        $this->getMediaItems()->each(function (Media $media) {
            $this->deleteConversionFilesForDeprecatedConversions($media);

            if ($media->responsive_images) {
                $this->deleteDeprecatedResponsiveImages($media);
            }

            if ($this->rateLimit) {
                usleep((1 / $this->rateLimit) * 1_000_000 * 2);
            }
        });
    }

    protected function deleteConversionFilesForDeprecatedConversions(Media $media): void
    {
        $conversionFilePaths = ConversionCollection::createForMedia($media)->getConversionsFiles($media->collection_name);

        $conversionPath = PathGeneratorFactory::create($media)->getPathForConversions($media);
        $conversionsDisk = $this->conversionsDiskName($media);
        $currentFilePaths = $this->fileSystem->disk($conversionsDisk)->files($conversionPath);

        collect($currentFilePaths)
            ->reject(fn (string $currentFilePath) => $conversionFilePaths->contains(basename($currentFilePath)))
            ->reject(fn (string $currentFilePath) => $media->file_name === basename($currentFilePath))
            ->each(function (string $currentFilePath) use ($media, $conversionsDisk) {
                if (! $this->isDryRun) {
                    $this->fileSystem->disk($conversionsDisk)->delete($currentFilePath);

                    $this->markConversionAsRemoved($media, $currentFilePath);
                }

                $this->info("Deprecated conversion file `{$currentFilePath}` ".($this->isDryRun ? 'found' : 'has been removed'));
            });
    }

    protected function deleteDeprecatedResponsiveImages(Media $media): void
    {
        $conversionNamesWithResponsiveImages = ConversionCollection::createForMedia($media)
            ->filter(fn (Conversion $conversion) => $conversion->shouldGenerateResponsiveImages())
            ->map(fn (Conversion $conversion) => $conversion->getName());

        if ($this->shouldGenerateResponsiveImagesForOriginal($media)) {
            $conversionNamesWithResponsiveImages->push('media_library_original');
        }

        /** @var array<int, string> $responsiveImagesGeneratedFor */
        $responsiveImagesGeneratedFor = array_keys($media->responsive_images);

        collect($responsiveImagesGeneratedFor)
            ->map(fn (string $generatedFor) => $media->responsiveImages($generatedFor))
            ->reject(fn (RegisteredResponsiveImages $responsiveImages) => $conversionNamesWithResponsiveImages->contains($responsiveImages->generatedFor))
            ->each(function (RegisteredResponsiveImages $responsiveImages) {
                if (! $this->isDryRun) {
                    $responsiveImages->delete();
                }
            });
    }

    protected function shouldGenerateResponsiveImagesForOriginal(Media $media): bool
    {
        if ($media->getCustomProperty(Media::RESPONSIVE_IMAGES_REQUESTED_CUSTOM_PROPERTY)) {
            return true;
        }

        $modelName = Arr::get(Relation::morphMap(), $media->model_type, $media->model_type);

        if (! class_exists($modelName)) {
            return true;
        }

        /** @var HasMedia $model */
        $model = app($modelName);

        $collection = $model->getMediaCollection($media->collection_name);

        if (! $collection) {
            return false;
        }

        return $collection->generateResponsiveImages;
    }

    protected function deleteOrphanedDirectories(): void
    {
        $diskNames = $this->diskNamesToSweep();

        foreach ($diskNames as $diskName) {
            if (is_null(config("filesystems.disks.{$diskName}"))) {
                throw DiskDoesNotExist::create($diskName);
            }
        }

        $prefix = config('media-library.prefix', '');

        if ($prefix !== '') {
            $prefix = trim($prefix, '/').'/';
        }

        $usedDirectoriesByDisk = $this->getUsedDirectoriesByDisk($prefix);

        foreach ($diskNames as $diskName) {
            /** @var array<int, string> $directories */
            $directories = $this->fileSystem->disk($diskName)->directories($prefix);

            collect($directories)
                ->map(fn (string $directory) => rtrim($directory, '/'))
                ->reject(fn (string $directory) => isset($usedDirectoriesByDisk[$diskName][$directory]))
                ->each(function (string $directory) use ($diskName) {
                    if (! $this->isDryRun) {
                        $this->fileSystem->disk($diskName)->deleteDirectory($directory);
                    }

                    if ($this->rateLimit) {
                        usleep((1 / $this->rateLimit) * 1_000_000);
                    }

                    $this->info("Orphaned media directory `{$directory}` on disk `{$diskName}` ".($this->isDryRun ? 'found' : 'has been removed'));
                });
        }
    }

    /** @return array<string, array<string, true>> */
    protected function getUsedDirectoriesByDisk(string $prefix): array
    {
        $usedDirectoriesByDisk = [];

        $this->mediaRepository->all()->each(function (Media $media) use (&$usedDirectoriesByDisk, $prefix): void {
            $pathGenerator = PathGeneratorFactory::create($media);
            $conversionsDisk = $this->conversionsDiskName($media);

            $pathsByDisk = [
                [$media->disk, $pathGenerator->getPath($media)],
                [$conversionsDisk, $pathGenerator->getPathForConversions($media)],
                [$conversionsDisk, $pathGenerator->getPathForResponsiveImages($media)],
            ];

            foreach ($pathsByDisk as [$diskName, $path]) {
                $directory = $this->getTopLevelDirectory($path, $prefix);

                if ($directory === null) {
                    continue;
                }

                $usedDirectoriesByDisk[$diskName][$directory] = true;
            }
        });

        return $usedDirectoriesByDisk;
    }

    /** @return array<int, string> */
    protected function diskNamesToSweep(): array
    {
        $disk = $this->argument('disk');

        if (is_string($disk) && $disk !== '') {
            return [$disk];
        }

        return $this->mediaRepository->allDiskNames()
            ->push(config('media-library.disk_name'))
            ->push(config('media-library.conversions_disk_name'))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    protected function getTopLevelDirectory(string $path, string $prefix): ?string
    {
        $path = trim($path, '/');
        $prefix = trim($prefix, '/');

        if ($path === '') {
            return null;
        }

        if ($prefix === '') {
            return Str::before($path, '/');
        }

        if (! Str::startsWith($path, "{$prefix}/")) {
            return null;
        }

        $directory = Str::before(Str::after($path, "{$prefix}/"), '/');

        return $directory === '' ? null : "{$prefix}/{$directory}";
    }

    protected function markConversionAsRemoved(Media $media, string $conversionPath): void
    {
        $conversionFile = pathinfo($conversionPath, PATHINFO_FILENAME);

        $media->getGeneratedConversions()
            ->dot()
            ->filter(
                fn (bool $isGenerated, string $generatedConversionName) => Str::contains($conversionFile, $generatedConversionName)
            )
            ->reject(
                fn (bool $isGenerated, string $generatedConversionName) => $this->conversionFileExists($media, $generatedConversionName)
            )
            ->each(
                fn (bool $isGenerated, string $conversionName) => $media->markAsConversionNotGenerated($conversionName)
            );

        $media->save();
    }

    protected function conversionFileExists(Media $media, string $conversionName): bool
    {
        $conversion = ConversionCollection::createForMedia($media)
            ->getConversions($media->collection_name)
            ->first(fn (Conversion $conversion) => $conversion->getName() === $conversionName);

        if (! $conversion) {
            return false;
        }

        $path = PathGeneratorFactory::create($media)->getPathForConversions($media).$conversion->getConversionFile($media);

        return $this->fileSystem->disk($this->conversionsDiskName($media))->exists($path);
    }

    protected function conversionsDiskName(Media $media): string
    {
        return $media->conversions_disk ?: $media->disk;
    }
}
