<?php

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\FileRemover\DefaultFileRemover;
use Spatie\MediaLibrary\Support\FileRemover\FileBaseFileRemover;
use Spatie\MediaLibrary\Support\PathGenerator\DefaultPathGenerator;
use Spatie\MediaLibrary\Tests\Support\PathGenerator\CustomDirectoryStructurePathGenerator;
use Spatie\MediaLibrary\Tests\TestSupport\TestCustomPathGenerator;
use Spatie\MediaLibrary\Tests\TestSupport\TestFileNamer;
use Spatie\MediaLibrary\Tests\TestSupport\TestModels\TestModel;
use Spatie\MediaLibrary\Tests\TestSupport\TestPathGenerator;

dataset('file removers', [
    'default' => DefaultFileRemover::class,
    'file based' => FileBaseFileRemover::class,
]);

it('will remove the files when deleting an object that has media', function () {
    $media = $this->testModel->addMedia($this->getTestJpg())->toMediaCollection('images');

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeTrue();

    $this->testModel->delete();

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeFalse();
});

it('will remove the files when deleting a media instance', function () {
    $media = $this->testModel->addMedia($this->getTestJpg())->toMediaCollection('images');

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeTrue();

    $media->delete();

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeFalse();
});

it('will remove the files without extension', function () {
    $media = $this->testModel->addMedia($this->getTestImageWithoutExtension())->toMediaCollection('images');

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeTrue();

    $media->delete();

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeFalse();
});

it('will remove files when deleting a media object with a custom path generator', function () {
    config(['media-library.path_generator' => TestPathGenerator::class]);

    $pathGenerator = new TestPathGenerator;

    $media = $this->testModel->addMedia($this->getTestJpg())->toMediaCollection('images');
    $path = $pathGenerator->getPath($media);

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeTrue();

    $this->testModel->delete();

    expect(File::isDirectory($this->getTempDirectory($path)))->toBeFalse();
});

it('will remove files when deleting a media object with a custom path and directory generator', function () {
    config(['media-library.path_generator' => CustomDirectoryStructurePathGenerator::class]);
    config(['media-library.file_remover_class' => FileBaseFileRemover::class]);

    $pathGenerator = new CustomDirectoryStructurePathGenerator;

    $media = $this->testModel->addMedia($this->getTestJpg())->toMediaCollection('images');
    $path = $pathGenerator->getPath($media);

    expect(File::exists($media->getPath()))->toBeTrue();

    $this->testModel->delete();

    expect(File::exists($media->getPath()))->toBeFalse();
});

it('will remove converted files when deleting a media object with a custom path and directory generator and custom removal class', function () {
    config(['media-library.path_generator' => CustomDirectoryStructurePathGenerator::class]);
    config(['media-library.file_remover_class' => FileBaseFileRemover::class]);

    $pathGenerator = new CustomDirectoryStructurePathGenerator;

    $media = $this->testModelWithConversion->addMedia($this->getTestJpg())->toMediaCollection('images');

    expect(File::exists($media->getPath()))->toBeTrue();
    expect(File::exists($media->getPath('thumb')))->toBeTrue();
    expect(File::exists($media->getPath('keep_original_format')))->toBeTrue();

    $media->delete();

    expect(File::exists($media->getPath()))->toBeFalse();
    expect(File::exists($media->getPath('thumb')))->toBeFalse();
    expect(File::exists($media->getPath('keep_original_format')))->toBeFalse();
});

it('will remove converted files and responsive images when deleting a media object with a custom path and directory generator and custom removal class', function () {
    config(['media-library.path_generator' => CustomDirectoryStructurePathGenerator::class]);
    config(['media-library.file_remover_class' => FileBaseFileRemover::class]);

    $media = $this->testModelWithConversionsOnOtherDisk->addMedia($this->getTestPng())->toMediaCollection('images');
    $pathGenerator = new CustomDirectoryStructurePathGenerator;

    expect(File::exists($media->getPath()))->toBeTrue();
    expect(Storage::disk($media->disk)->exists($pathGenerator->getPathForResponsiveImages($media).'test___thumb_50_63.jpg'))->toBeTrue();

    $media->delete();

    expect(File::exists($media->getPath()))->toBeFalse();
    expect(Storage::disk($media->disk)->exists($pathGenerator->getPathForResponsiveImages($media).'test___thumb_50_63.jpg'))->toBeFalse();

});

it('will remove responsive images from the conversions disk when deleting a media object with the file based removal class', function () {
    config(['media-library.file_remover_class' => FileBaseFileRemover::class]);

    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->storingConversionsOnDisk('secondMediaDisk')
        ->toMediaCollection();

    expect(Storage::disk('secondMediaDisk')->allFiles("{$media->id}/responsive-images"))->not->toBeEmpty();

    $media->delete();

    expect(Storage::disk('secondMediaDisk')->allFiles())->toBe([]);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('will remove responsive images of a conversion from the conversions disk with the default removal class', function () {
    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->storingConversionsOnDisk('secondMediaDisk')
        ->toMediaCollection();

    $responsiveImages = Storage::disk('secondMediaDisk')->allFiles("{$media->id}/responsive-images");

    expect($responsiveImages)->toContain("{$media->id}/responsive-images/test___thumb_50_41.jpg");

    app(DefaultFileRemover::class)->removeResponsiveImages($media, 'thumb');

    expect(Storage::disk('secondMediaDisk')->allFiles("{$media->id}/responsive-images"))->toEqualCanonicalizing(
        array_values(array_diff($responsiveImages, ["{$media->id}/responsive-images/test___thumb_50_41.jpg"]))
    );
});

it('will NOT remove other files within the same folder when deleting a media object with a custom path and directory generator', function () {
    config(['media-library.path_generator' => CustomDirectoryStructurePathGenerator::class]);
    config(['media-library.file_remover_class' => FileBaseFileRemover::class]);

    $media = $this->testModel->addMedia($this->getTestJpg())->toMediaCollection('images');
    $media2 = $this->testModel->addMedia($this->getTestPng())->toMediaCollection('images');

    expect(File::exists($media->getPath()))->toBeTrue();
    expect(File::exists($media2->getPath()))->toBeTrue();

    $media->delete();

    expect(File::exists($media->getPath()))->toBeFalse();
    expect(File::exists($media2->getPath()))->toBeTrue();
});

it('will NOT remove other files within the same folder when deleting a media object with similar image names saved on same custom path and directory generator', function () {

    config(['media-library.path_generator' => TestCustomPathGenerator::class]);
    config(['media-library.file_remover_class' => FileBaseFileRemover::class]);

    $media = $this->testModel->addMedia($this->getTestJpg())->toMediaCollection('images');
    $media2 = $this->testModel->addMedia($this->getTestImageEndingWithUnderscore())->toMediaCollection('images');

    expect(File::exists($media->getPath()))->toBeTrue();
    expect(File::exists($media2->getPath()))->toBeTrue();

    $media->delete();

    expect(File::exists($media->getPath()))->toBeFalse();
    expect(File::exists($media2->getPath()))->toBeTrue();
});

it('keeps the new file when replacing a single file with one that has the same name in a shared directory', function (string $fileRemover) {
    config(['media-library.path_generator' => CustomDirectoryStructurePathGenerator::class]);
    config(['media-library.file_remover_class' => $fileRemover]);

    $testModelClass = new class extends TestModel
    {
        public function registerMediaCollections(): void
        {
            $this->addMediaCollection('report')->singleFile();
        }
    };

    $testModel = $testModelClass::find($this->testModel->id);

    $first = $testModel->addMediaFromString('first')->usingFileName('report.txt')->toMediaCollection('report');
    $second = $testModel->addMediaFromString('second')->usingFileName('report.txt')->toMediaCollection('report');

    expect(Media::find($first->id))->toBeNull();
    expect(Media::find($second->id))->not->toBeNull();
    expect(Storage::disk('public')->allFiles())->toBe(['my-images/report.txt']);
    expect(Storage::disk('public')->get('my-images/report.txt'))->toBe('second');
})->with('file removers');

it('keeps the original, conversions and responsive images that another media item still uses', function (string $fileRemover, string $conversionsDisk) {
    config(['media-library.path_generator' => CustomDirectoryStructurePathGenerator::class]);
    config(['media-library.file_remover_class' => $fileRemover]);

    $addMedia = fn () => $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withResponsiveImages()
        ->storingConversionsOnDisk($conversionsDisk)
        ->toMediaCollection();

    $storedFiles = fn () => collect(['public', 'secondMediaDisk'])
        ->flatMap(fn (string $disk) => collect(Storage::disk($disk)->allFiles())
            ->mapWithKeys(fn (string $path) => ["{$disk}:{$path}" => sha1(Storage::disk($disk)->get($path))]))
        ->all();

    $first = $addMedia();
    $second = $addMedia();

    $filesBeforeDelete = $storedFiles();

    expect($filesBeforeDelete)->toHaveKeys([
        'public:my-images/test.jpg',
        "{$conversionsDisk}:my-images/c/test-thumb.jpg",
        "{$conversionsDisk}:my-images/cri/test___thumb_50_41.jpg",
        "{$conversionsDisk}:my-images/cri/test___media_library_original_340_280.jpg",
    ]);

    $first->fresh()->delete();

    expect($storedFiles())->toBe($filesBeforeDelete);

    $second->fresh()->delete();

    expect(Storage::disk('public')->exists('my-images/test.jpg'))->toBeFalse();
    expect(Storage::disk($conversionsDisk)->exists('my-images/c/test-thumb.jpg'))->toBeFalse();
    expect(Storage::disk($conversionsDisk)->exists('my-images/cri/test___thumb_50_41.jpg'))->toBeFalse();
})->with('file removers')->with(['public', 'secondMediaDisk']);

it('keeps conversions that are shared with a file that has a different extension', function (string $fileRemover) {
    config(['media-library.path_generator' => CustomDirectoryStructurePathGenerator::class]);
    config(['media-library.file_remover_class' => $fileRemover]);

    $jpg = $this->testModelWithConversion->addMedia($this->getTestJpg())->toMediaCollection();
    $png = $this->testModelWithConversion->addMedia($this->getTestPng())->toMediaCollection();

    expect($jpg->getPath('thumb'))->toBe($png->getPath('thumb'));

    $thumb = file_get_contents($png->getPath('thumb'));

    $jpg->delete();

    expect(File::exists($jpg->getPath()))->toBeFalse();
    expect(File::exists($png->getPath()))->toBeTrue();
    expect(file_get_contents($png->getPath('thumb')))->toBe($thumb);
})->with('file removers');

it('keeps a file with the same name in a nested directory of another media item', function (string $fileRemover) {
    $pathGenerator = new class extends DefaultPathGenerator
    {
        protected function getBasePath(Media $media): string
        {
            return $media->collection_name;
        }
    };

    config(['media-library.path_generator' => $pathGenerator::class]);
    config(['media-library.file_remover_class' => $fileRemover]);

    $parent = $this->testModel->addMediaFromString('parent')->usingFileName('report.txt')->toMediaCollection('reports');
    $this->testModel->addMediaFromString('nested')->usingFileName('report.txt')->toMediaCollection('reports/2026');

    $parent->delete();

    expect(Storage::disk('public')->allFiles())->toBe(['reports/2026/report.txt']);
    expect(Storage::disk('public')->get('reports/2026/report.txt'))->toBe('nested');
})->with('file removers');

it('does not look for other media when the default path generator is used', function (string $fileRemover) {
    config(['media-library.file_remover_class' => $fileRemover]);

    $media = $this->testModel->addMedia($this->getTestJpg())->toMediaCollection();

    DB::enableQueryLog();

    $media->delete();

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query) => str_contains($query, 'file_name')))->toBeEmpty();
    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with('file removers');

it('will remove a file when another media item has the same path on a different disk', function (string $fileRemover) {
    config(['media-library.path_generator' => CustomDirectoryStructurePathGenerator::class]);
    config(['media-library.file_remover_class' => $fileRemover]);

    $first = $this->testModel->addMediaFromString('first')->usingFileName('report.txt')->toMediaCollection('default', 'public');
    $this->testModel->addMediaFromString('second')->usingFileName('report.txt')->toMediaCollection('default', 'secondMediaDisk');

    $first->delete();

    expect(Storage::disk('public')->allFiles())->toBe([]);
    expect(Storage::disk('secondMediaDisk')->get('my-images/report.txt'))->toBe('second');
})->with('file removers');

it('will remove conversion files when using custom file namer', function () {
    config(['media-library.path_generator' => DefaultPathGenerator::class]);
    config(['media-library.file_namer' => TestFileNamer::class]);

    $media = $this->testModelWithConversion->addMedia($this->getTestJpg())->toMediaCollection('images');

    expect(File::exists($media->getPath('thumb')))->toBeTrue();
    expect(File::exists($media->getPath('keep_original_format')))->toBeTrue();

    $media->delete();

    expect(File::exists($media->getPath()))->toBeFalse();
    expect(File::exists($media->getPath('thumb')))->toBeFalse();
    expect(File::exists($media->getPath('keep_original_format')))->toBeFalse();
    expect(File::exists($this->getMediaDirectory($media->getKey()).'/conversions'))->toBeFalse();
});

it('will remove responsive images when using custom file namer', function () {
    config(['media-library.path_generator' => DefaultPathGenerator::class]);
    config(['media-library.file_namer' => TestFileNamer::class]);

    $media = $this->testModelWithResponsiveImages->addMedia($this->getTestJpg())->toMediaCollection('images');

    expect(File::exists($this->getMediaDirectory($media->getKey()).'/conversions'))->toBeTrue();
    expect(File::exists($this->getMediaDirectory($media->getKey()).'/responsive-images'))->toBeTrue();
    expect(File::exists($this->getMediaDirectory($media->getKey())))->toBeTrue();

    $media->delete();

    expect(File::exists($media->getPath()))->toBeFalse();
    expect(File::exists($this->getMediaDirectory($media->getKey()).'/conversions'))->toBeFalse();
    expect(File::exists($this->getMediaDirectory($media->getKey()).'/responsive-images'))->toBeFalse();
    expect(File::exists($this->getMediaDirectory($media->getKey())))->toBeFalse();
});

it('will remove all files when the prefix has a leading or trailing slash', function (string $prefix) {
    config(['media-library.prefix' => $prefix]);

    $media = $this->testModelWithResponsiveImages->addMedia($this->getTestJpg())->toMediaCollection();

    expect(Storage::disk('public')->allFiles("prefix/{$media->id}/conversions"))->not->toBeEmpty();
    expect(Storage::disk('public')->allFiles("prefix/{$media->id}/responsive-images"))->not->toBeEmpty();

    $media->delete();

    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with(['/prefix', 'prefix/']);

it('will not remove the files when should delete preserving media returns true', function () {
    $testModelClass = new class extends TestModel
    {
        public function shouldDeletePreservingMedia(): bool
        {
            return true;
        }
    };

    $testModel = $testModelClass::find($this->testModel->id);

    $media = $testModel->addMedia($this->getTestJpg())->toMediaCollection('images');

    $testModel = $testModel->fresh();

    $testModel->delete();

    $this->assertNotNull(Media::find($media->id));
});

it('will remove the files when should delete preserving media returns false', function () {
    $testModelClass = new class extends TestModel
    {
        public function shouldDeletePreservingMedia(): bool
        {
            return false;
        }
    };

    $testModel = $testModelClass::find($this->testModel->id);

    $media = $testModel->addMedia($this->getTestJpg())->toMediaCollection('images');

    $testModel = $testModel->fresh();

    $testModel->delete();

    expect(Media::find($media->id))->toBeNull();
});

it('will not remove the file when model uses softdelete', function () {
    $testModelClass = new class extends TestModel
    {
        use SoftDeletes;
    };

    /** @var TestModel $testModel */
    $testModel = $testModelClass::find($this->testModel->id);

    $media = $testModel->addMedia($this->getTestJpg())->toMediaCollection('images');

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeTrue();

    $testModel = $testModel->fresh();

    $testModel->delete();

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeTrue();
});

it('will remove the file when model uses softdelete with force', function () {
    $testModelClass = new class extends TestModel
    {
        use SoftDeletes;
    };

    /** @var TestModel $testModel */
    $testModel = $testModelClass::find($this->testModel->id);

    $media = $testModel->addMedia($this->getTestJpg())->toMediaCollection('images');

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeTrue();

    $testModel = $testModel->fresh();

    $testModel->forceDelete();

    expect(File::isDirectory($this->getMediaDirectory($media->id)))->toBeFalse();
});
