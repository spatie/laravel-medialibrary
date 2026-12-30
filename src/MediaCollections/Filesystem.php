<?php

namespace Spatie\MediaLibrary\MediaCollections;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use League\Flysystem\WhitespacePathNormalizer;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Spatie\MediaLibrary\MediaCollections\Exceptions\DiskCannotBeAccessed;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileDoesNotExist;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\File;
use Spatie\MediaLibrary\Support\FileNamer\FileNamer;
use Spatie\MediaLibrary\Support\FileRemover\FileRemoverFactory;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Spatie\MediaLibrary\Support\RemoteFile;
use Spatie\MediaLibrary\Support\S3FileCopier;

class Filesystem
{
    protected array $customRemoteHeaders = [];

    public function __construct(
        protected Factory $filesystem
    ) {}

    public function add(string $file, Media $media, ?string $targetFileName = null): bool
    {
        try {
            $this->copyToMediaLibrary($file, $media, null, $targetFileName);
        } catch (DiskCannotBeAccessed $exception) {
            return false;
        } catch (FilesystemException $exception) {
            $media->forceDelete();

            throw $exception;
        }

        event(new MediaHasBeenAddedEvent($media));

        app(FileManipulator::class)->createDerivedFiles($media);

        return true;
    }

    public function addRemote(RemoteFile $file, Media $media, ?string $targetFileName = null): bool
    {
        try {
            $this->copyToMediaLibraryFromRemote($file, $media, null, $targetFileName);
        } catch (DiskCannotBeAccessed $exception) {
            return false;
        } catch (FilesystemException $exception) {
            $media->forceDelete();

            throw $exception;
        }

        event(new MediaHasBeenAddedEvent($media));

        app(FileManipulator::class)->createDerivedFiles($media);

        return true;
    }

    public function addCopy(string $file, Media $media, Media $source, bool $copyOriginalResponsiveImages, ?string $targetFileName = null): bool
    {
        try {
            $this->copyToMediaLibrary($file, $media, null, $targetFileName);
        } catch (DiskCannotBeAccessed $exception) {
            return false;
        } catch (FilesystemException $exception) {
            $media->forceDelete();

            throw $exception;
        }

        $copiedConversionNames = $this->copyConversions($source, $media, $copyOriginalResponsiveImages);

        event(new MediaHasBeenAddedEvent($media));

        $missingConversionNames = array_diff($media->getMediaConversionNames(), $copiedConversionNames);

        if (count($missingConversionNames) > 0) {
            app(FileManipulator::class)->createDerivedFiles($media, $missingConversionNames);
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    protected function copyConversions(Media $source, Media $media, bool $copyOriginalResponsiveImages): array
    {
        if (($source->conversions_disk ?: $source->disk) !== $media->conversions_disk) {
            return [];
        }

        $sourceConversions = ConversionCollection::createForMedia($source)->keyBy(fn (Conversion $conversion) => $conversion->getName());
        $sourceResponsiveImages = $source->responsive_images ?? [];

        $filesByName = [];
        $namesWithResponsiveImages = [];

        foreach (ConversionCollection::createForMedia($media)->getConversions($media->collection_name) as $conversion) {
            $name = $conversion->getName();
            $sourceFile = $sourceConversions->get($name)?->getConversionFile($source);
            $file = $conversion->getConversionFile($media);

            if (! $source->hasGeneratedConversion($name) || $sourceFile === null) {
                continue;
            }

            if (pathinfo($sourceFile, PATHINFO_EXTENSION) !== pathinfo($file, PATHINFO_EXTENSION)) {
                continue;
            }

            if ($conversion->shouldGenerateResponsiveImages() && ! isset($sourceResponsiveImages[$name])) {
                continue;
            }

            $filesByName[$name] = [$this->getConversionDirectory($source).$sourceFile => $this->getConversionDirectory($media).$file];

            if ($conversion->shouldGenerateResponsiveImages()) {
                $namesWithResponsiveImages[] = $name;
            }
        }

        if ($copyOriginalResponsiveImages && $source->file_name === $media->file_name && isset($sourceResponsiveImages['media_library_original'])) {
            $filesByName['media_library_original'] = [];
            $namesWithResponsiveImages[] = 'media_library_original';
        }

        foreach ($namesWithResponsiveImages as $name) {
            foreach ($sourceResponsiveImages[$name]['urls'] ?? [] as $fileName) {
                $filesByName[$name][$this->getResponsiveImagesDirectory($source).$fileName] = $this->getResponsiveImagesDirectory($media).$fileName;
            }
        }

        $failedFiles = $this->copyFilesOnDisk(array_merge(...array_values($filesByName)), $media);

        $copiedNames = array_keys(array_filter(
            $filesByName,
            fn (array $files) => count(array_intersect(array_keys($files), $failedFiles)) === 0,
        ));

        $copiedConversionNames = array_values(array_diff($copiedNames, ['media_library_original']));

        $media->generated_conversions = array_fill_keys($copiedConversionNames, true);
        $media->responsive_images = Arr::only($sourceResponsiveImages, array_intersect($namesWithResponsiveImages, $copiedNames));
        $media->save();

        return $copiedConversionNames;
    }

    /**
     * @param  array<string, string>  $destinationsByFile
     * @return array<int, string>
     */
    protected function copyFilesOnDisk(array $destinationsByFile, Media $media): array
    {
        $disk = $this->filesystem->disk($media->conversions_disk);

        if ($disk instanceof AwsS3V3Adapter) {
            $headers = $this->getRemoteHeadersForFile($media->file_name, $media->getCustomHeaders(), $media->mime_type);

            return app(S3FileCopier::class)->copy($disk, $destinationsByFile, $headers['ACL'] ?? null);
        }

        $failedFiles = [];

        foreach ($destinationsByFile as $file => $destination) {
            try {
                $this->copyFileOnDisk($file, $destination, $media->conversions_disk);
            } catch (DiskCannotBeAccessed|FilesystemException) {
                $failedFiles[] = $file;
            }
        }

        return $failedFiles;
    }

    public function prepareCopyFileOnDisk(RemoteFile $file, Media $media, string $destination): void
    {
        $this->copyFileOnDisk($file->getKey(), $destination, $media->disk);
    }

    public function copyToMediaLibraryFromRemote(RemoteFile $file, Media $media, ?string $type = null, ?string $targetFileName = null): void
    {
        $destinationFileName = $targetFileName ?: $file->getFilename();

        $destination = $this->getMediaDirectory($media, $type).$destinationFileName;

        $diskDriverName = (in_array($type, ['conversions', 'responsiveImages']))
            ? $media->getConversionsDiskDriverName()
            : $media->getDiskDriverName();

        if ($this->shouldCopyFileOnDisk($file, $media, $diskDriverName)) {
            $this->prepareCopyFileOnDisk($file, $media, $destination);

            return;
        }

        $storage = Storage::disk($file->getDisk());

        $customHeaders = $media->getCustomHeaders();

        if (in_array($type, ['conversions', 'responsiveImages'])) {
            unset($customHeaders['ContentType']);
        }

        $headers = $diskDriverName === 'local'
            ? []
            : $this->getRemoteHeadersForFile(
                $file->getKey(),
                $customHeaders,
                $storage->mimeType($file->getKey())
            );

        $this->streamFileToDisk(
            $storage->getDriver()->readStream($file->getKey()),
            $destination,
            $media->disk,
            $headers
        );
    }

    protected function shouldCopyFileOnDisk(RemoteFile $file, Media $media, string $diskDriverName): bool
    {
        if ($file->getDisk() !== $media->disk) {
            return false;
        }

        if ($diskDriverName === 'local') {
            return true;
        }

        if (count($media->getCustomHeaders()) > 0) {
            return false;
        }

        if ((is_countable(config('media-library.remote.extra_headers')) ? count(config('media-library.remote.extra_headers')) : 0) > 0) {
            return false;
        }

        return true;
    }

    protected function copyFileOnDisk(string $file, string $destination, string $disk): void
    {
        $success = $this->filesystem
            ->disk($disk)
            ->copy($file, $destination);

        if (! $success) {
            throw DiskCannotBeAccessed::create($disk);
        }
    }

    protected function streamFileToDisk($stream, string $destination, string $disk, array $headers): void
    {
        $this->filesystem->disk($disk)
            ->getDriver()->writeStream(
                $destination,
                $stream,
                $headers
            );
    }

    public function copyToMediaLibrary(string $pathToFile, Media $media, ?string $type = null, ?string $targetFileName = null): void
    {
        $destinationFileName = $targetFileName ?: pathinfo($pathToFile, PATHINFO_BASENAME);

        $destination = $this->getMediaDirectory($media, $type).$destinationFileName;

        $file = fopen($pathToFile, 'r');

        if ($file === false) {
            throw FileDoesNotExist::create($pathToFile);
        }

        $diskName = (in_array($type, ['conversions', 'responsiveImages']))
            ? $media->conversions_disk
            : $media->disk;

        $diskDriverName = (in_array($type, ['conversions', 'responsiveImages']))
            ? $media->getConversionsDiskDriverName()
            : $media->getDiskDriverName();

        if ($diskDriverName === 'local') {
            $success = $this->filesystem
                ->disk($diskName)
                ->put($destination, $file);

            fclose($file);

            if (! $success) {
                throw DiskCannotBeAccessed::create($diskName);
            }

            return;
        }

        $customHeaders = $media->getCustomHeaders();

        if (in_array($type, ['conversions', 'responsiveImages'])) {
            unset($customHeaders['ContentType']);
        }

        $success = $this->filesystem
            ->disk($diskName)
            ->put(
                $destination,
                $file,
                $this->getRemoteHeadersForFile($pathToFile, $customHeaders),
            );

        if (is_resource($file)) {
            fclose($file);
        }

        if (! $success) {
            throw DiskCannotBeAccessed::create($diskName);
        }
    }

    public function addCustomRemoteHeaders(array $customRemoteHeaders): void
    {
        $this->customRemoteHeaders = $customRemoteHeaders;
    }

    public function getRemoteHeadersForFile(
        string $file,
        array $mediaCustomHeaders = [],
        ?string $mimeType = null
    ): array {
        $mimeTypeHeader = ['ContentType' => $mimeType ?: File::getMimeType($file)];

        $extraHeaders = config('media-library.remote.extra_headers');

        return array_merge(
            $mimeTypeHeader,
            $extraHeaders,
            $this->customRemoteHeaders,
            $mediaCustomHeaders
        );
    }

    public function getStream(Media $media)
    {
        $sourceFile = $this->getMediaDirectory($media).$media->file_name;

        return $this->filesystem->disk($media->disk)->readStream($sourceFile);
    }

    public function getConversionStream(Media $media, string $conversion)
    {
        $sourceFile = $media->getPathRelativeToRoot($conversion);

        return $this->filesystem->disk($media->conversions_disk)->readStream($sourceFile);
    }

    public function copyFromMediaLibrary(Media $media, string $targetFile): string
    {
        file_put_contents($targetFile, $this->getStream($media));

        return $targetFile;
    }

    public function removeAllFiles(Media $media): void
    {
        $fileRemover = FileRemoverFactory::create($media);

        $fileRemover->removeAllFiles($media);
    }

    public function removeFile(Media $media, string $path): void
    {
        $fileRemover = FileRemoverFactory::create($media);

        $fileRemover->removeFile($path, $media->disk);
    }

    public function removeResponsiveImages(Media $media, string $conversionName = 'media_library_original'): void
    {
        $this->filesystem
            ->disk($media->conversions_disk ?: $media->disk)
            ->delete($this->getResponsiveImagePaths($media, $conversionName));
    }

    /** @return array<int, string> */
    public function getResponsiveImagePaths(Media $media, string $conversionName = 'media_library_original'): array
    {
        /** @var FileNamer $fileNamer */
        $fileNamer = app(config('media-library.file_namer'));
        $mediaFilename = $fileNamer->responsiveFileName($media->name);

        $responsiveImagesDirectory = $this->getResponsiveImagesDirectory($media);

        $disk = $this->filesystem->disk($media->conversions_disk ?: $media->disk);

        $allFilePaths = $disk->allFiles($responsiveImagesDirectory);

        // Match the width and height too, so `thumb` does not match `thumbnail`
        $pattern = '/'.preg_quote($mediaFilename.'___'.$conversionName, '/').'_\d+_\d+\./';

        return array_values(array_filter(
            $allFilePaths,
            static fn (string $path) => Str::isMatch($pattern, $path)
        ));
    }

    public function syncFileNames(Media $media): void
    {
        $this->renameMediaFile($media);

        $this->renameConversionFiles($media);
    }

    public function syncMediaPath(Media $media): void
    {
        $factory = PathGeneratorFactory::create($media);

        $oldMedia = (clone $media)->fill($media->getOriginal());

        $oldPath = $factory->getPath($oldMedia);
        $newPath = $factory->getPath($media);

        if ($oldPath !== $newPath) {
            $this->moveDirectory($media->disk, $media->getDiskDriverName(), $oldPath, $newPath);
        }

        $conversionsDiskName = $media->conversions_disk ?: $media->disk;

        if ($conversionsDiskName === $media->disk) {
            return;
        }

        $pathNormalizer = new WhitespacePathNormalizer;

        foreach (['getPathForConversions', 'getPathForResponsiveImages'] as $method) {
            $oldPath = $pathNormalizer->normalizePath($factory->{$method}($oldMedia)).'/';
            $newPath = $pathNormalizer->normalizePath($factory->{$method}($media)).'/';

            if ($oldPath === $newPath) {
                continue;
            }

            if (! $this->filesystem->disk($conversionsDiskName)->directoryExists($oldPath)) {
                continue;
            }

            $this->moveDirectory($conversionsDiskName, $media->getConversionsDiskDriverName(), $oldPath, $newPath);
        }
    }

    protected function moveDirectory(string $diskName, string $diskDriverName, string $oldPath, string $newPath): void
    {
        $disk = $this->filesystem->disk($diskName);

        // If the media is stored on S3, we need to move all files in the directory
        if ($diskDriverName === 's3') {
            foreach ($disk->allFiles($oldPath) as $file) {
                $disk->move($file, str_replace($oldPath, $newPath, $file));
            }

            return;
        }

        $disk->move($oldPath, $newPath);
    }

    protected function renameMediaFile(Media $media): void
    {
        $newFileName = $media->file_name;
        $oldFileName = $media->getOriginal('file_name');

        $mediaDirectory = $this->getMediaDirectory($media);

        $oldFile = "{$mediaDirectory}/{$oldFileName}";
        $newFile = "{$mediaDirectory}/{$newFileName}";

        $this->filesystem->disk($media->disk)->move($oldFile, $newFile);
    }

    protected function renameConversionFiles(Media $media): void
    {
        $mediaWithOldFileName = config('media-library.media_model')::find($media->getKey());
        $mediaWithOldFileName->file_name = $mediaWithOldFileName->getOriginal('file_name');

        $conversionDirectory = $this->getConversionDirectory($media);

        $conversionCollection = ConversionCollection::createForMedia($media);

        foreach ($media->getMediaConversionNames() as $conversionName) {
            $conversion = $conversionCollection->getByName($conversionName);

            $oldFile = $conversionDirectory.$conversion->getConversionFile($mediaWithOldFileName);
            $newFile = $conversionDirectory.$conversion->getConversionFile($media);

            $disk = $this->filesystem->disk($media->conversions_disk);

            // A media conversion file might be missing, waiting to be generated, failed etc.
            if (! $disk->exists($oldFile)) {
                continue;
            }

            $disk->move($oldFile, $newFile);
        }
    }

    public function getMediaDirectory(Media $media, ?string $type = null): string
    {
        $directory = null;
        $pathGenerator = PathGeneratorFactory::create($media);

        if (! $type) {
            $directory = $pathGenerator->getPath($media);
        }

        if ($type === 'conversions') {
            $directory = $pathGenerator->getPathForConversions($media);
        }

        if ($type === 'responsiveImages') {
            $directory = $pathGenerator->getPathForResponsiveImages($media);
        }

        return $directory;
    }

    public function getConversionDirectory(Media $media): string
    {
        return $this->getMediaDirectory($media, 'conversions');
    }

    public function getResponsiveImagesDirectory(Media $media): string
    {
        return $this->getMediaDirectory($media, 'responsiveImages');
    }
}
