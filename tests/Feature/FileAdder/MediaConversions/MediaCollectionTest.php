<?php

use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;
use Spatie\MediaLibrary\MediaCollections\File;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Tests\TestSupport\TestModels\TestModelWithConversion;
use Spatie\MediaLibrary\Tests\TestSupport\TestModels\TestModelWithoutMediaConversions;

it('will use the disk from a media collection', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this->addMediaCollection('images')
                ->useDisk('secondMediaDisk');
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $media = $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');

    $this->assertFileDoesNotExist($this->getTempDirectory('media').'/'.$media->id.'/test.jpg');

    $this->assertFileExists($this->getTempDirectory('media2').'/'.$media->id.'/test.jpg');

    $media = $model->addMedia($this->getTestJpg())->toMediaCollection('other-images');

    $this->assertFileExists($this->getTempDirectory('media').'/'.$media->id.'/test.jpg');
});

it('will not use the disk name of the collection if a diskname is specified while adding', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this->addMediaCollection('images')
                ->useDisk('secondMediaDisk');
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $media = $model->addMedia($this->getTestJpg())->toMediaCollection('images', 'public');

    $this->assertFileExists($this->getTempDirectory('media').'/'.$media->id.'/test.jpg');

    $this->assertFileDoesNotExist($this->getTempDirectory('media2').'/'.$media->id.'/test.jpg');
});

it('can register media conversions when defining media collections', function () {
    $testModel = new class extends TestModelWithoutMediaConversions
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('images')
                ->registerMediaConversions(function (Media $media) {
                    $this
                        ->addMediaConversion('thumb')
                        ->greyscale();
                });
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $media = $model->addMedia($this->getTestJpg())->toMediaCollection('images', 'public');

    $this->assertFileExists($this->getTempDirectory('media').'/'.$media->id.'/conversions/test-thumb.jpg');
});

it('will not use media conversions from an unrelated collection', function () {
    $testModel = new class extends TestModelWithoutMediaConversions
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('images')
                ->registerMediaConversions(function (Media $media) {
                    $this
                        ->addMediaConversion('thumb')
                        ->greyscale();
                });
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $media = $model->addMedia($this->getTestJpg())->toMediaCollection('unrelated-collection');

    $this->assertFileDoesNotExist($this->getTempDirectory('media').'/'.$media->id.'/conversions/test-thumb.jpg');
});

it('will use conversions defined in conversions and conversions defined in collections', function () {
    $testModel = new class extends TestModelWithoutMediaConversions
    {
        public function registerMediaConversions(?Media $media = null): void
        {
            $this
                ->addMediaConversion('another-thumb')
                ->greyscale();
        }

        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('images')
                ->registerMediaConversions(function (?Media $media = null) {
                    $this
                        ->addMediaConversion('thumb')
                        ->greyscale();
                });
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $media = $model->addMedia($this->getTestJpg())->toMediaCollection('images', 'public');

    $this->assertFileExists($this->getTempDirectory('media').'/'.$media->id.'/conversions/test-thumb.jpg');

    $this->assertFileExists($this->getTempDirectory('media').'/'.$media->id.'/conversions/test-another-thumb.jpg');
});

it('can accept certain files', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('images')
                ->acceptsFile(fn (File $file) => $file->mimeType === 'image/jpeg');
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');

    $this->expectException(FileUnacceptableForCollection::class);

    $model->addMedia($this->getTestPdf())->preservingOriginal()->toMediaCollection('images');
});

it('can guard against invalid mimetypes', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('images')
                ->acceptsMimeTypes(['image/jpeg']);
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');

    $this->expectException(FileUnacceptableForCollection::class);

    $model->addMedia($this->getTestPdf())->preservingOriginal()->toMediaCollection('images');
});

it('can generate responsive images', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('images')
                ->withResponsiveImages();
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');

    $media = $model->getMedia('images')->first();

    $this->assertEquals([
        '/media/1/responsive-images/test___media_library_original_340_280.jpg',
        '/media/1/responsive-images/test___media_library_original_284_234.jpg',
        '/media/1/responsive-images/test___media_library_original_237_195.jpg',
    ], $media->getResponsiveImageUrls());

    expect($media->getResponsiveImageUrls('non-existing-conversion'))->toEqual([]);
});

it('can generate responsive images on condition', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('images')
                ->withResponsiveImagesIf(true);
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');

    $media = $model->getMedia('images')->first();

    $this->assertEquals([
        '/media/1/responsive-images/test___media_library_original_340_280.jpg',
        '/media/1/responsive-images/test___media_library_original_284_234.jpg',
        '/media/1/responsive-images/test___media_library_original_237_195.jpg',
    ], $media->getResponsiveImageUrls());

    expect($media->getResponsiveImageUrls('non-existing-conversion'))->toEqual([]);
});

test('if the single file method is specified it will delete all other media and will only keep the new one', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('images')
                ->singleFile();
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');
    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');
    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');

    expect($model->getMedia('images'))->toHaveCount(1);
});

test('a single file collection keeps the media that was just added even when it has a lower order column', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('avatar')
                ->singleFile();
        }
    };

    $bucket = $testModel::create(['name' => 'bucket']);

    $bucketMedia = [];
    foreach (range(1, 5) as $index) {
        $bucketMedia[$index] = $bucket
            ->addMedia($this->getTestJpg())
            ->preservingOriginal()
            ->usingFileName("bucket-{$index}.jpg")
            ->toMediaCollection('incoming');
    }

    $destination = $testModel::create(['name' => 'destination']);
    $bucketMedia[5]->copy($destination, 'avatar');

    $bucketMedia[3]->delete();
    $bucketMedia[4]->delete();
    $bucketMedia[5]->delete();

    $newBucketMedia = $bucket
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->usingFileName('bucket-new.jpg')
        ->toMediaCollection('incoming');

    expect($newBucketMedia->order_column)->toBeLessThan(5);

    $newBucketMedia->copy($destination, 'avatar');

    expect($destination->fresh()->getMedia('avatar'))->toHaveCount(1);
    expect($destination->fresh()->getFirstMedia('avatar')->file_name)->toBe('bucket-new.jpg');
});

test('files added to an unsaved model are processed with the settings of their own file adder', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('avatar')
                ->singleFile();
        }
    };

    foreach (['first', 'second'] as $name) {
        $model = new $testModel(['name' => $name]);

        $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('avatar');
        $model->addMedia($this->getTestPng())->preservingOriginal()->withResponsiveImages()->toMediaCollection('avatar');
        $model->save();

        $media = $model->fresh()->getMedia('avatar');

        expect($media)->toHaveCount(1);
        expect($media->first()->file_name)->toBe('test.png');
        expect($media->first()->getResponsiveImageUrls())->not->toBeEmpty();
    }
});

test('a clone of an unsaved model can be saved with its pending media', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('avatar')
                ->singleFile();
        }
    };

    $model = new $testModel(['name' => 'original']);
    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('avatar');

    $clone = clone $model;
    $clone->save();

    expect($clone->fresh()->getMedia('avatar'))->toHaveCount(1);
});

test('if the only keeps latest method is specified it will delete all other media and will only keep the latest n ones', function () {
    $testModel = new class extends TestModelWithConversion
    {
        public function registerMediaCollections(): void
        {
            $this
                ->addMediaCollection('images')
                ->onlyKeepLatest(3);
        }
    };

    $model = $testModel::create(['name' => 'testmodel']);

    $firstFile = $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');
    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');
    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');
    $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');

    $this->assertFalse($model->getMedia('images')->contains(fn ($model) => $model->is($firstFile)));
    expect($model->getMedia('images'))->toHaveCount(3);
});

test('collection size limits are enforced when the media relation is already loaded', function (int $limit, array $fileNames, array $expectedFileNames, int $preloadAfter) {
    $testModel = new class extends TestModelWithConversion
    {
        public static int $limit;

        public function registerMediaCollections(): void
        {
            $collection = $this->addMediaCollection('images');

            self::$limit === 1
                ? $collection->singleFile()
                : $collection->onlyKeepLatest(self::$limit);
        }
    };

    $testModel::$limit = $limit;

    $model = $testModel::create(['name' => 'testmodel']);
    $otherModel = $testModel::create(['name' => 'other model']);
    $otherModelMedia = $otherModel->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');
    $otherCollectionMedia = $model->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('other-images');
    $addedMedia = [];

    foreach ($fileNames as $index => $fileName) {
        if ($index === $preloadAfter) {
            $model->getMedia('images');
        }

        $addedMedia[] = $model->addMedia($this->getTestJpg())->preservingOriginal()->usingFileName($fileName)->toMediaCollection('images');
    }

    expect($model->fresh()->getMedia('images')->pluck('file_name')->all())->toBe($expectedFileNames);
    expect($model->getMedia('images')->pluck('file_name')->all())->toBe($expectedFileNames);

    foreach ($addedMedia as $media) {
        $shouldExist = in_array($media->file_name, $expectedFileNames);

        expect(file_exists($media->getPath()))->toBe($shouldExist);
        expect(file_exists($media->getPath('thumb')))->toBe($shouldExist);
    }

    foreach ([$otherModelMedia, $otherCollectionMedia] as $media) {
        expect($media->fresh())->not->toBeNull();
        expect(file_exists($media->getPath()))->toBeTrue();
        expect(file_exists($media->getPath('thumb')))->toBeTrue();
    }
})->with([
    'single file' => [1, ['1.jpg', '2.jpg'], ['2.jpg']],
    'latest two' => [2, ['1.jpg', '2.jpg', '3.jpg'], ['2.jpg', '3.jpg']],
])->with(['empty relation' => 0, 'existing media' => 1]);
