<?php

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Tests\TestSupport\TestUuidPathGenerator;
use Spatie\MediaLibrary\Tests\TestSupport\TestUuidSeparatedPathGenerator;

it('can get the sum of all media item sizes', function () {
    $mediaItem = $this
        ->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection();
    expect($mediaItem->size)->toBeGreaterThan(0);

    $anotherMediaItem = $this
        ->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection();
    expect($anotherMediaItem->size)->toBeGreaterThan(0);

    $mediaCollection = Media::get();

    $totalSize = $mediaCollection->totalSizeInBytes();

    expect($totalSize)->toEqual($mediaItem->size + $anotherMediaItem->size);
});

it('can get registered media collections', function () {
    // the 'avatar' media collection is registered in
    // \Spatie\MediaLibrary\Tests\TestSupport\TestModels\TestModel->registerMediaCollections()
    $collections = $this->testModel->getRegisteredMediaCollections();

    expect($collections)->toHaveCount(1);
    expect($collections->first())->toBeInstanceOf(MediaCollection::class);
    expect($collections->first()->name)->toEqual('avatar');
});

it('doesnt move media on change', function () {
    config([
        'media-library.path_generator' => TestUuidPathGenerator::class,
        'media-library.moves_media_on_update' => false,
    ]);

    $mediaItem = $this
        ->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection();

    $oldMediaPath = $mediaItem->getPath();

    expect($oldMediaPath)->toBeFile();

    $mediaItem->update(['uuid' => Str::uuid()]);

    $this->assertNotEquals($oldMediaPath, $mediaItem->getPath());
    expect($oldMediaPath)->toBeFile();
    $this->assertFileDoesNotExist($mediaItem->getPath());
});

it('moves media on change without a separate conversions disk', function (?string $conversionsDisk) {
    config([
        'media-library.path_generator' => TestUuidPathGenerator::class,
        'media-library.moves_media_on_update' => true,
    ]);

    $mediaItem = $this
        ->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withResponsiveImages()
        ->toMediaCollection();

    $mediaItem->updateQuietly(['conversions_disk' => $conversionsDisk]);
    $oldMediaPath = $mediaItem->getPath();
    $oldUuid = $mediaItem->uuid;
    $files = collect(Storage::disk('public')->allFiles())
        ->mapWithKeys(fn (string $path) => [$path => Storage::disk('public')->get($path)]);

    expect($oldMediaPath)->toBeFile();

    $mediaItem->update(['uuid' => Str::uuid()]);

    $this->assertNotEquals($oldMediaPath, $mediaItem->getPath());
    $this->assertFileDoesNotExist($oldMediaPath);
    expect($mediaItem->getPath())->toBeFile();

    foreach ($files as $oldPath => $contents) {
        expect(Storage::disk('public')->exists($oldPath))->toBeFalse();
        expect(Storage::disk('public')->get(str_replace($oldUuid, $mediaItem->uuid, $oldPath)))->toBe($contents);
    }
})->with(['public', null, '']);

it('moves conversions and responsive images on change', function (string $pathGenerator, string $originalDisk, string $conversionsDisk) {
    if (in_array('s3_disk', [$originalDisk, $conversionsDisk]) && ! canTestS3()) {
        $this->markTestSkipped('S3 is not configured');
    }

    config([
        'media-library.path_generator' => $pathGenerator,
        'media-library.moves_media_on_update' => true,
    ]);

    $mediaItem = $this
        ->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withResponsiveImages()
        ->storingConversionsOnDisk($conversionsDisk)
        ->toMediaCollection('default', $originalDisk);

    $oldUuid = $mediaItem->uuid;
    $originalPath = $mediaItem->getPathRelativeToRoot();
    $originalContents = Storage::disk($originalDisk)->get($originalPath);
    $derivedFiles = collect(Storage::disk($conversionsDisk)->allFiles())
        ->filter(fn (string $path) => str_contains($path, $oldUuid) && $path !== $originalPath)
        ->mapWithKeys(fn (string $path) => [$path => Storage::disk($conversionsDisk)->get($path)]);

    expect($derivedFiles)->not->toBeEmpty();

    $mediaItem->update(['uuid' => Str::uuid()]);

    expect(Storage::disk($originalDisk)->exists($originalPath))->toBe($originalPath === $mediaItem->getPathRelativeToRoot());
    expect(Storage::disk($originalDisk)->get($mediaItem->getPathRelativeToRoot()))->toBe($originalContents);

    foreach ($derivedFiles as $oldPath => $contents) {
        $newPath = str_replace($oldUuid, $mediaItem->uuid, $oldPath);

        expect(Storage::disk($conversionsDisk)->exists($oldPath))->toBeFalse();
        expect(Storage::disk($conversionsDisk)->get($newPath))->toBe($contents);
    }

    $mediaItem->delete();
})->with([
    'nested paths' => TestUuidPathGenerator::class,
    'separate paths' => TestUuidSeparatedPathGenerator::class,
])->with([
    'separate local disks' => ['public', 'secondMediaDisk'],
    'local originals and S3 conversions' => ['public', 's3_disk'],
    'S3 originals and local conversions' => ['s3_disk', 'secondMediaDisk'],
]);

it('can move media before conversions have been generated on a separate disk', function () {
    config([
        'media-library.path_generator' => TestUuidPathGenerator::class,
        'media-library.moves_media_on_update' => true,
    ]);

    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->storingConversionsOnDisk('secondMediaDisk')
        ->toMediaCollection();

    $originalContents = Storage::disk('public')->get($media->getPathRelativeToRoot());

    $media->update(['uuid' => Str::uuid()]);

    expect(Storage::disk('public')->get($media->getPathRelativeToRoot()))->toBe($originalContents);
    expect(Storage::disk('secondMediaDisk')->allFiles())->toBe([]);
});
