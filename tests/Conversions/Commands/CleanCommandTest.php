<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Exceptions\DiskDoesNotExist;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\UrlGenerator\DefaultUrlGenerator;
use Spatie\MediaLibrary\Tests\Support\PathGenerator\CustomPathGenerator;
use Spatie\MediaLibrary\Tests\Support\PathGenerator\SeparatedPathGenerator;
use Spatie\MediaLibrary\Tests\TestSupport\TestModels\TestModel;
use Spatie\MediaLibrary\Tests\TestSupport\TestModels\TestModelWithConversion;
use Spatie\MediaLibrary\Tests\TestSupport\TestPathGenerators\TestPathGeneratorConversionsInOriginalImageDirectory;

beforeEach(function () {
    $this->media['model1']['collection1'] = $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection1');

    $this->media['model1']['collection2'] = $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection2');

    $this->media['model2']['collection1'] = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection1');

    $this->media['model2']['collection2'] = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection2');

    $this->media['model3']['collection1'] = $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection1');

    mkdir($this->getMediaDirectory("{$this->media['model1']['collection1']->id}/conversions"));
    mkdir($this->getMediaDirectory("{$this->media['model1']['collection2']->id}/conversions"));

    expect($this->getMediaDirectory("{$this->media['model1']['collection1']->id}/test.jpg"))->toBeFile();
    expect($this->getMediaDirectory("{$this->media['model1']['collection2']->id}/test.jpg"))->toBeFile();
    expect($this->getMediaDirectory("{$this->media['model2']['collection1']->id}/test.jpg"))->toBeFile();
    expect($this->getMediaDirectory("{$this->media['model2']['collection2']->id}/test.jpg"))->toBeFile();
});

it('can clean deprecated conversion files with none arguments given', function () {
    $media = $this->media['model2']['collection1'];
    $deprecatedImage = $this->getMediaDirectory("{$media->id}/conversions/test-deprecated.jpg");

    touch($deprecatedImage);
    expect($deprecatedImage)->toBeFile();

    $this->artisan('media-library:clean');

    $this->assertFileDoesNotExist($deprecatedImage);
    expect($this->getMediaDirectory("{$media->id}/conversions/test-thumb.jpg"))->toBeFile();
});

test('generated conversion are cleared after cleanup', function () {
    /** @var Media $media */
    $media = $this->media['model2']['collection1'];

    Media::where('id', '<>', $media->id)->delete();

    $media->markAsConversionGenerated('test-deprecated');
    $media->markAsConversionGenerated('test.deprecated');

    $media->save();

    expect($media->refresh()->hasGeneratedConversion('test-deprecated'))->toBeTrue();
    expect($media->refresh()->hasGeneratedConversion('test.deprecated'))->toBeTrue();

    $deprecatedImage1 = $this->getMediaDirectory("{$media->id}/conversions/test-deprecated.jpg");
    $deprecatedImage2 = $this->getMediaDirectory("{$media->id}/conversions/test.deprecated.jpg");

    touch($deprecatedImage1);
    touch($deprecatedImage2);

    $this->artisan('media-library:clean');

    $media->refresh();

    expect($media->hasGeneratedConversion('test-deprecated'))->toBeFalse();
    expect($media->hasGeneratedConversion('test.deprecated'))->toBeFalse();
});

test('a live conversion keeps its generated flag when a deprecated file shares its name', function () {
    /** @var Media $media */
    $media = $this->media['model2']['collection1'];

    expect($media->refresh()->hasGeneratedConversion('thumb'))->toBeTrue();

    $liveConversion = $this->getMediaDirectory("{$media->id}/conversions/test-thumb.jpg");
    $deprecatedImage = $this->getMediaDirectory("{$media->id}/conversions/test-thumb.png");

    touch($deprecatedImage);

    $this->artisan('media-library:clean');

    $this->assertFileDoesNotExist($deprecatedImage);
    expect($liveConversion)->toBeFile();
    expect($media->refresh()->hasGeneratedConversion('thumb'))->toBeTrue();
});

test('a live conversion that changes the file format keeps its generated flag', function () {
    $testModelClass = new class extends TestModel
    {
        public function registerMediaConversions(?Media $media = null): void
        {
            $this->addMediaConversion('thumb')->width(50)->format('webp')->nonQueued();
        }
    };

    $media = $testModelClass::create(['name' => 'test'])
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection();

    $deprecatedImage = $this->getMediaDirectory("{$media->id}/conversions/test-thumb.jpg");

    touch($deprecatedImage);

    $this->artisan('media-library:clean');

    $this->assertFileDoesNotExist($deprecatedImage);
    expect($this->getMediaDirectory("{$media->id}/conversions/test-thumb.webp"))->toBeFile();
    expect($media->refresh()->hasGeneratedConversion('thumb'))->toBeTrue();
});

it('can clean deprecated conversion files from a specific model type', function () {
    $media1 = $this->media['model1']['collection1'];
    $media2 = $this->media['model2']['collection1'];

    $deprecatedImage1 = $this->getMediaDirectory("{$media1->id}/conversions/deprecated.jpg");
    $deprecatedImage2 = $this->getMediaDirectory("{$media2->id}/conversions/deprecated.jpg");
    touch($deprecatedImage1);
    touch($deprecatedImage2);

    $this->artisan('media-library:clean', [
        'modelType' => TestModelWithConversion::class,
    ]);

    expect($deprecatedImage1)->toBeFile();
    $this->assertFileDoesNotExist($deprecatedImage2);
});

it('can clean deprecated conversion files from a specific collection', function () {
    $media1 = $this->media['model1']['collection1'];
    $media2 = $this->media['model1']['collection2'];

    $deprecatedImage1 = $this->getMediaDirectory("{$media1->id}/conversions/deprecated.jpg");
    $deprecatedImage2 = $this->getMediaDirectory("{$media2->id}/conversions/deprecated.jpg");
    touch($deprecatedImage1);
    touch($deprecatedImage2);

    $this->artisan('media-library:clean', [
        'collectionName' => 'collection2',
    ]);

    expect($deprecatedImage1)->toBeFile();
    $this->assertFileDoesNotExist($deprecatedImage2);
});

it('can clean deprecated conversion files from a specific model type and collection', function () {
    $media1 = $this->media['model1']['collection1'];
    $media2 = $this->media['model1']['collection2'];
    $media3 = $this->media['model2']['collection1'];

    $deprecatedImage1 = $this->getMediaDirectory("{$media1->id}/conversions/deprecated.jpg");
    $deprecatedImage2 = $this->getMediaDirectory("{$media2->id}/conversions/deprecated.jpg");
    $deprecatedImage3 = $this->getMediaDirectory("{$media3->id}/conversions/deprecated.jpg");

    touch($deprecatedImage1);
    touch($deprecatedImage2);
    touch($deprecatedImage3);

    $this->artisan('media-library:clean', [
        'modelType' => TestModel::class,
        'collectionName' => 'collection1',
    ]);

    $this->assertFileDoesNotExist($deprecatedImage1);
    expect($deprecatedImage2)->toBeFile();
    expect($deprecatedImage3)->toBeFile();
});

it('can clean orphan files in the media disk', function () {
    // Dirty delete
    DB::table('media')->delete($this->media['model1']['collection1']->id);

    $this->artisan('media-library:clean');

    $this->assertFileDoesNotExist($this->getMediaDirectory($this->media['model1']['collection1']->id));
    expect($this->getMediaDirectory("{$this->media['model1']['collection2']->id}/test.jpg"))->toBeFile();
});

it('can clean orphan files using `registerMediaConversionsUsingModelInstance` in the media disk', function () {
    // Dirty delete
    DB::table('media')->delete($this->media['model3']['collection1']->id);

    $this->artisan('media-library:clean');

    $this->assertFileDoesNotExist($this->getMediaDirectory($this->media['model3']['collection1']->id));
});

it('can clean orphaned directories when using a custom path generator', function () {
    config()->set('media-library.path_generator', CustomPathGenerator::class);

    $media = TestModel::create(['name' => 'test.jpg'])
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection1');

    $liveDirectory = $this->getMediaDirectory(md5($media->id));
    expect("{$liveDirectory}/test.jpg")->toBeFile();

    // Simulate a leftover directory whose media record no longer exists. Its
    // name follows the custom (non-numeric) layout, so the old ID-based
    // cleanup would never match it.
    $orphanDirectory = $this->getMediaDirectory(md5('orphan'));
    mkdir($orphanDirectory);
    touch("{$orphanDirectory}/test.jpg");
    expect($orphanDirectory)->toBeDirectory();

    $this->artisan('media-library:clean');

    $this->assertDirectoryDoesNotExist($orphanDirectory);
    expect($liveDirectory)->toBeDirectory();
    expect("{$liveDirectory}/test.jpg")->toBeFile();
});

it('keeps cleaning orphaned directories for the default numeric path generator', function () {
    DB::table('media')->delete($this->media['model1']['collection1']->id);

    $orphanDirectory = $this->getMediaDirectory($this->media['model1']['collection1']->id);
    expect($orphanDirectory)->toBeDirectory();

    $this->artisan('media-library:clean');

    $this->assertDirectoryDoesNotExist($orphanDirectory);
    expect($this->getMediaDirectory($this->media['model1']['collection2']->id))->toBeDirectory();
});

it('keeps every live custom directory on its storage disk', function () {
    $testModel = new class extends TestModelWithConversion {};
    $testModel->name = 'test';
    $testModel->save();

    config()->set('media-library.custom_path_generators', [
        $testModel::class => SeparatedPathGenerator::class,
    ]);
    config()->set('media-library.prefix', 'media');

    $media = $testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->storingConversionsOnDisk('secondMediaDisk')
        ->toMediaCollection('collection1');

    $originalDirectory = $this->getMediaDirectory("media/0/{$media->id}");
    $conversionDirectory = $this->getTempDirectory("media2/media/conversions/{$media->id}");
    $responsiveImagesDirectory = $this->getTempDirectory("media2/media/responsive-images/{$media->id}");
    mkdir($responsiveImagesDirectory, recursive: true);
    touch("{$responsiveImagesDirectory}/responsive.jpg");

    $unusedConversionsDirectory = $this->getMediaDirectory('media/conversions');
    mkdir($unusedConversionsDirectory);

    $this->artisan('media-library:clean');

    expect($originalDirectory)->toBeDirectory();
    expect("{$originalDirectory}/test.jpg")->toBeFile();
    expect($conversionDirectory)->toBeDirectory();
    expect("{$conversionDirectory}/test-thumb.jpg")->toBeFile();
    expect($responsiveImagesDirectory)->toBeDirectory();
    expect("{$responsiveImagesDirectory}/responsive.jpg")->toBeFile();
    $this->assertDirectoryDoesNotExist($unusedConversionsDirectory);
});

it('keeps live media when the prefix has a trailing slash', function () {
    config()->set('media-library.prefix', 'prefix/');

    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection1');

    $this->artisan('media-library:clean');

    expect($this->getMediaDirectory("prefix/{$media->id}/test.jpg"))->toBeFile();
});

it('can clean responsive images for deprecated conversions', function () {
    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection();

    $deprecatedResponsiveImageFileName = "{$media->file_name}___deprecatedConversion_50_41.jpg";
    $deprecatedReponsiveImagesPath = $this->getMediaDirectory("{$media->id}/responsive-images/{$deprecatedResponsiveImageFileName}");
    touch($deprecatedReponsiveImagesPath);

    $originalResponsiveImagesContent = $media->responsive_images;
    $newResponsiveImages = $originalResponsiveImagesContent;
    $newResponsiveImages['deprecatedConversion'] = $originalResponsiveImagesContent['thumb'];
    $newResponsiveImages['deprecatedConversion']['urls'][0] = $deprecatedResponsiveImageFileName;
    $media->responsive_images = $newResponsiveImages;
    $media->save();

    $this->artisan('media-library:clean');

    $media->refresh();

    expect($media->responsive_images)->toEqual($originalResponsiveImagesContent);
    $this->assertFileDoesNotExist($deprecatedReponsiveImagesPath);
});

it('can clean responsive images for deprecated conversions on the conversions disk', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->storingConversionsOnDisk('secondMediaDisk')
        ->toMediaCollection();

    $fileName = 'test___deprecatedConversion_50_41.jpg';
    $path = "{$media->id}/responsive-images/{$fileName}";
    Storage::disk('secondMediaDisk')->put($path, 'deprecated');

    $media->responsive_images = ['deprecatedConversion' => ['urls' => [$fileName]]];
    $media->save();

    $this->artisan('media-library:clean');

    expect(Storage::disk('secondMediaDisk')->exists($path))->toBeFalse();
});

it('can clean responsive images for active conversions without responsive images', function () {
    $media = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection();

    $thumbResponsiveImageFileName = "{$media->file_name}___thumb_340_280.jpg";
    $thumbReponsiveImagesPath = $this->getMediaDirectory("{$media->id}/responsive-images/{$thumbResponsiveImageFileName}");
    mkdir($this->getMediaDirectory("{$media->id}/responsive-images"));
    touch($thumbReponsiveImagesPath);

    $originalResponsiveImagesContent = $media->responsive_images;
    $newResponsiveImages = $originalResponsiveImagesContent;
    $newResponsiveImages['thumb']['base64svg'] = 'data:image/svg+xml;base64,PCPg==';
    $newResponsiveImages['thumb']['urls'][0] = $thumbResponsiveImageFileName;
    $media->responsive_images = $newResponsiveImages;
    $media->save();

    $this->artisan('media-library:clean');

    $media->refresh();

    expect($media->responsive_images)->toEqual($originalResponsiveImagesContent);
    $this->assertFileDoesNotExist($thumbReponsiveImagesPath);
});

it('can clean responsive images for original when collection no longer generates responsive images', function () {
    $media = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection();

    $originalResponsiveImageFileName = "{$media->file_name}___media_library_original_340_280.jpg";
    $responsiveImagesDir = $this->getMediaDirectory("{$media->id}/responsive-images");
    mkdir($responsiveImagesDir);
    $originalResponsiveImagesPath = $responsiveImagesDir.'/'.$originalResponsiveImageFileName;
    touch($originalResponsiveImagesPath);

    $media->responsive_images = [
        'media_library_original' => [
            'base64svg' => 'data:image/svg+xml;base64,PCPg==',
            'urls' => [$originalResponsiveImageFileName],
        ],
    ];
    $media->save();

    $this->artisan('media-library:clean');

    $media->refresh();

    expect($media->responsive_images)->toBeEmpty();
    $this->assertFileDoesNotExist($originalResponsiveImagesPath);
});

it('will throw an exception when using a non existing disk', function () {
    $this->expectException(DiskDoesNotExist::class);

    config(['media-library.disk_name' => 'diskdoesnotexist']);

    $this->artisan('media-library:clean')
        ->assertExitCode(1);
});

it('can clean deprecated conversion files in custom path', function () {
    $this->config = app('config');

    $this->urlGenerator = new DefaultUrlGenerator($this->config);

    $this->pathGenerator = new CustomPathGenerator;

    $this->urlGenerator->setPathGenerator($this->pathGenerator);

    config()->set('media-library.custom_path_generators', [
        TestModelWithConversion::class => CustomPathGenerator::class,
    ]);

    $media = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection();

    $deprecatedImage = $this->getMediaDirectory(md5($media->id).'/c/test-deprecated.jpg');

    touch($deprecatedImage);
    expect($deprecatedImage)->toBeFile();

    $this->artisan('media-library:clean');

    $this->assertFileDoesNotExist($deprecatedImage);
    expect($this->getMediaDirectory(md5($media->id).'/c/test-thumb.jpg'))->toBeFile();
});

it('can clean deprecated conversion files in same path as original image', function () {
    $this->config = app('config');

    $this->urlGenerator = new DefaultUrlGenerator($this->config);

    $this->pathGenerator = new TestPathGeneratorConversionsInOriginalImageDirectory;

    $this->urlGenerator->setPathGenerator($this->pathGenerator);

    config()->set('media-library.custom_path_generators', [
        TestModelWithConversion::class => TestPathGeneratorConversionsInOriginalImageDirectory::class,
    ]);

    $media = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection();

    $deprecatedImage = $this->getMediaDirectory("{$media->id}/test-deprecated.jpg");

    touch($deprecatedImage);
    expect($deprecatedImage)->toBeFile();

    $this->artisan('media-library:clean');

    $this->assertFileDoesNotExist($deprecatedImage);
    expect($this->getMediaDirectory("{$media->id}/test-thumb.jpg"))->toBeFile();
    expect($this->getMediaDirectory("{$media->id}/test.jpg"))->toBeFile();
});

it('can clean orphaned media items when enabled', function () {
    $mediaToDelete = TestModel::create(['name' => 'test.jpg'])
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection1');

    $mediaToKeep = TestModel::create(['name' => 'test.jpg'])
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection1');

    // Delete quietly to avoid deleting the related media file.
    $mediaToDelete->model->deletePreservingMedia();

    $this->artisan('media-library:clean', [
        '--delete-orphaned' => 'true',
    ]);

    // Media should be deleted from the database.
    $this->assertDatabaseMissing('media', [
        'id' => $mediaToDelete->id,
    ]);

    // This media should still exist.
    $this->assertDatabaseHas('media', [
        'id' => $mediaToKeep->id,
    ]);
});

it('can clean orphaned media items when enabled for specific collections', function () {
    $mediaToClean = TestModel::create(['name' => 'test.jpg'])
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection-to-clean');

    $mediaToKeep = TestModel::create(['name' => 'test.jpg'])
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection-to-keep');

    // Delete quietly to avoid deleting the related media file.
    $mediaToClean->model->deletePreservingMedia();
    $mediaToKeep->model->deletePreservingMedia();

    $this->artisan('media-library:clean', [
        '--delete-orphaned' => 'true',
        'collectionName' => 'collection-to-clean',
    ]);

    // Media should be deleted from the database.
    $this->assertDatabaseMissing('media', [
        'id' => $mediaToClean->id,
    ]);

    // This media should still exist.
    $this->assertDatabaseHas('media', [
        'id' => $mediaToKeep->id,
    ]);
});

it('will not clean orphaned media items when disabled', function () {
    $media = TestModel::create(['name' => 'test.jpg'])
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->toMediaCollection('collection1');

    // Delete quietly to avoid deleting the related media file.
    $media->model->deletePreservingMedia();

    // Without the `--delete-orphaned` flag, the orphaned media should remain.
    $this->artisan('media-library:clean');

    // This media should still exist.
    $this->assertDatabaseHas('media', [
        'id' => $media->id,
    ]);
});

it('can clean deprecated conversion files stored on a separate conversions disk', function () {
    $media = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->storingConversionsOnDisk('secondMediaDisk')
        ->toMediaCollection('collection1');

    $conversionsDirectory = $this->getTempDirectory("media2/{$media->id}/conversions");
    $deprecatedImage = "{$conversionsDirectory}/test-deprecated.jpg";

    touch($deprecatedImage);
    expect($deprecatedImage)->toBeFile();

    $this->artisan('media-library:clean');

    $this->assertFileDoesNotExist($deprecatedImage);
    expect("{$conversionsDirectory}/test-thumb.jpg")->toBeFile();
});

it('will not touch the original disk when looking for deprecated conversions on a separate disk', function () {
    $media = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->storingConversionsOnDisk('secondMediaDisk')
        ->toMediaCollection('collection1');

    $conversionsDirectoryOnOriginalDisk = $this->getMediaDirectory("{$media->id}/conversions");
    mkdir($conversionsDirectoryOnOriginalDisk, 0777, true);

    $strayFileOnOriginalDisk = "{$conversionsDirectoryOnOriginalDisk}/test-deprecated.jpg";
    touch($strayFileOnOriginalDisk);

    $this->artisan('media-library:clean');

    expect($strayFileOnOriginalDisk)->toBeFile();
});

it('can clean orphaned directories on the conversions disk', function () {
    $media = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->storingConversionsOnDisk('secondMediaDisk')
        ->toMediaCollection('collection1');

    $orphanedDirectory = $this->getTempDirectory('media2/9999');
    mkdir($orphanedDirectory, 0777, true);

    $this->artisan('media-library:clean');

    $this->assertDirectoryDoesNotExist($orphanedDirectory);
    $this->assertDirectoryExists($this->getTempDirectory("media2/{$media->id}"));
});

it('only cleans orphaned directories on the given disk when a disk argument is passed', function () {
    $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->storingConversionsOnDisk('secondMediaDisk')
        ->toMediaCollection('collection1');

    $orphanedOnPublicDisk = $this->getMediaDirectory('9998');
    $orphanedOnSecondDisk = $this->getTempDirectory('media2/9999');

    mkdir($orphanedOnPublicDisk, 0777, true);
    mkdir($orphanedOnSecondDisk, 0777, true);

    $this->artisan('media-library:clean', ['disk' => 'public']);

    $this->assertDirectoryDoesNotExist($orphanedOnPublicDisk);
    $this->assertDirectoryExists($orphanedOnSecondDisk);
});

it('will not clean media items on soft deleted models', function () {
    $testModelClass = new class extends TestModel
    {
        use SoftDeletes;
    };

    /** @var TestModel $testModel */
    $testModel = $testModelClass::find($this->testModel->id);

    $media = $testModel->addMedia($this->getTestJpg())->toMediaCollection('images');

    $testModel->deletePreservingMedia();

    $this->artisan('media-library:clean', [
        '--delete-orphaned' => 'true',
    ]);

    // This media should still exist.
    $this->assertDatabaseHas('media', [
        'id' => $media->id,
    ]);
});

it('will not clean media items on models hidden by a global scope', function (bool $useMorphMap, ?string $collectionName) {
    $testModelClass = new class extends TestModel
    {
        protected static function booted(): void
        {
            self::addGlobalScope('hidden', fn (Builder $query) => $query->where('name', '!=', 'test'));
        }
    };

    if ($useMorphMap) {
        Relation::morphMap(['scoped-parent' => $testModelClass::class]);
    }

    /** @var TestModel $testModel */
    $testModel = $testModelClass::withoutGlobalScopes()->find($this->testModel->id);

    $media = $testModel->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');

    $missingParent = $testModelClass::create(['name' => 'visible']);
    $orphan = $missingParent->addMedia($this->getTestJpg())->preservingOriginal()->toMediaCollection('images');
    DB::table('test_models')->where('id', $missingParent->id)->delete();

    expect($testModelClass::find($testModel->id))->toBeNull();

    $this->artisan('media-library:clean', [
        '--delete-orphaned' => 'true',
        'collectionName' => $collectionName,
    ]);

    $this->assertDatabaseHas('media', [
        'id' => $media->id,
    ]);
    $this->assertDatabaseMissing('media', [
        'id' => $orphan->id,
    ]);
    expect($this->getMediaDirectory("{$media->id}/test.jpg"))->toBeFile();
    $this->assertFileDoesNotExist($this->getMediaDirectory("{$orphan->id}/test.jpg"));
})->with([
    'unfiltered' => [false, null],
    'morph map and collection filter' => [true, 'images'],
]);
