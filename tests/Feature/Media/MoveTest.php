<?php

use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Exceptions\DiskCannotBeAccessed;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Tests\TestSupport\TestModels\TestModel;

it('can move media from one model to another', function () {
    $model = TestModel::create(['name' => 'test']);

    $media = $model
        ->addMedia($this->getTestJpg())
        ->usingName('custom-name')
        ->withCustomProperties(['custom-property-name' => 'custom-property-value'])
        ->toMediaCollection();

    $this->assertFileExists($this->getMediaDirectory($media->id.'/test.jpg'));

    $anotherModel = TestModel::create(['name' => 'another-test']);

    $movedMedia = $media->move($anotherModel, 'images');

    expect($model->getMedia('default'))->toHaveCount(0);
    $this->assertFileDoesNotExist($this->getMediaDirectory($media->id.'/test.jpg'));

    expect($anotherModel->getMedia('images'))->toHaveCount(1);
    $this->assertFileExists($this->getMediaDirectory($movedMedia->id.'/test.jpg'));
    expect($anotherModel->id)->toEqual($movedMedia->model->id);
    expect('custom-name')->toEqual($movedMedia->name);
    expect('custom-property-value')->toEqual($movedMedia->getCustomProperty('custom-property-name'));
});

it('can move media from one model to another on a specific disk', function () {
    $diskName = 'secondMediaDisk';

    $model = TestModel::create(['name' => 'test']);

    $media = $model
        ->addMedia($this->getTestJpg())
        ->usingName('custom-name')
        ->withCustomProperties(['custom-property-name' => 'custom-property-value'])
        ->toMediaCollection();

    $this->assertFileExists($this->getMediaDirectory($media->id.'/test.jpg'));

    $anotherModel = TestModel::create(['name' => 'another-test']);

    $movedMedia = $media->move($anotherModel, 'images', $diskName);

    expect($model->getMedia('default'))->toHaveCount(0);
    $this->assertFileDoesNotExist($this->getMediaDirectory($media->id.'/test.jpg'));

    expect($anotherModel->getMedia('images'))->toHaveCount(1);
    $this->assertFileExists($this->getTempDirectory('media2').'/'.$movedMedia->id.'/test.jpg');
    expect('images')->toEqual($movedMedia->collection_name);
    expect($diskName)->toEqual($movedMedia->disk);
    expect($anotherModel->id)->toEqual($movedMedia->model->id);
    expect('custom-name')->toEqual($movedMedia->name);
    expect('custom-property-value')->toEqual($movedMedia->getCustomProperty('custom-property-name'));
});

it('keeps the original media when its file cannot be read', function (string $method) {
    $media = TestModel::create(['name' => 'test'])
        ->addMedia($this->getTestJpg())
        ->toMediaCollection();

    $contents = file_get_contents($media->getPath());

    $disk = Mockery::mock(Storage::disk('public'));
    $disk->shouldReceive('readStream')->once()->andReturnNull();
    Storage::set('public', $disk);

    $anotherModel = TestModel::create(['name' => 'another-test']);

    expect(fn () => $media->{$method}($anotherModel))->toThrow(DiskCannotBeAccessed::class);

    expect(Media::query()->pluck('id')->all())->toBe([$media->id])
        ->and(file_get_contents($media->getPath()))->toBe($contents);
})->with(['move', 'copy']);

it('can move an empty file', function () {
    $path = $this->getTempDirectory('empty.txt');
    touch($path);

    $media = TestModel::create(['name' => 'test'])->addMedia($path)->toMediaCollection();

    $movedMedia = $media->move(TestModel::create(['name' => 'another-test']));

    expect($movedMedia->size)->toBe(0)
        ->and($movedMedia->getPath())->toBeFile();
});
