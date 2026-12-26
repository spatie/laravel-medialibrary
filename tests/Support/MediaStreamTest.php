<?php

use Illuminate\Support\Facades\Route;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\MediaStream;
use Spatie\MediaLibrary\Tests\TestSupport\TestMediaModel;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    foreach (range(1, 3) as $i) {
        $this
            ->testModel
            ->addMedia($this->getTestJpg())
            ->preservingOriginal()
            ->toMediaCollection();
    }
});

it('can return a stream of media', function () {
    $zipStreamResponse = MediaStream::create('my-media.zip')->addMedia(Media::all());

    expect($zipStreamResponse->getMediaItems()->count())->toEqual(count(Media::all()));

    Route::get('stream-test', fn () => $zipStreamResponse);

    $response = $this->get('stream-test');

    expect($response->baseResponse)->toBeInstanceOf(StreamedResponse::class);
});

it('can return a stream of multiple files with the same filename', function () {
    $zipStreamResponse = MediaStream::create('my-media.zip')->addMedia(Media::all());

    ob_start();
    @$zipStreamResponse->toResponse(request())->sendContent();
    $content = ob_get_contents();
    ob_end_clean();

    $temporaryDirectory = (new TemporaryDirectory)->create();
    file_put_contents($temporaryDirectory->path('response.zip'), $content);

    $this->assertFileExistsInZip($temporaryDirectory->path('response.zip'), 'test.jpg');
    $this->assertFileExistsInZip($temporaryDirectory->path('response.zip'), 'test (1).jpg');
    $this->assertFileExistsInZip($temporaryDirectory->path('response.zip'), 'test (2).jpg');
});

it('skips ZIP entry names already used by another file', function () {
    $files = [
        ['report.txt', 'first report'],
        ['report (1).txt', 'separate report'],
        ['report.txt', 'second report'],
    ];

    $stream = MediaStream::create('reports.zip');

    foreach ($files as [$name, $content]) {
        $media = $this->testModel
            ->addMediaFromString($content)
            ->usingFileName($name)
            ->sanitizingFileName(fn (string $fileName) => $fileName)
            ->toMediaCollection();

        $stream->addMedia($media);
    }

    $directory = (new TemporaryDirectory)->create();
    $path = $directory->path('reports.zip');
    $output = fopen($path, 'wb');

    $stream->useZipOptions(function (array &$options) use ($output) {
        $options['outputStream'] = $output;
        $options['sendHttpHeaders'] = false;
    })->getZipStream();

    fclose($output);

    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();

    try {
        expect($zip->numFiles)->toBe(3)
            ->and($zip->getNameIndex(2))->toBe('report (2).txt')
            ->and($zip->getFromName('report.txt'))->toBe('first report')
            ->and($zip->getFromName('report (1).txt'))->toBe('separate report')
            ->and($zip->getFromName('report (2).txt'))->toBe('second report');
    } finally {
        $zip->close();
        $directory->delete();
    }
});

it('will respect the filename set by getDownloadFilename method', function () {
    $zipStreamResponse = MediaStream::create('my-media.zip')
        ->addMedia(Media::find(1))
        ->addMedia(TestMediaModel::find(2))
        ->addMedia(TestMediaModel::find(2));

    ob_start();
    @$zipStreamResponse->toResponse(request())->sendContent();
    $content = ob_get_contents();
    ob_end_clean();

    $temporaryDirectory = (new TemporaryDirectory)->create();
    file_put_contents($temporaryDirectory->path('response.zip'), $content);

    $this->assertFileExistsInZip($temporaryDirectory->path('response.zip'), 'test.jpg');
    $this->assertFileExistsInZip($temporaryDirectory->path('response.zip'), 'overriden_testing.jpg');
    $this->assertFileExistsInZip($temporaryDirectory->path('response.zip'), 'overriden_testing (1).jpg');
});

test('media can be added to it one by one', function () {
    $zipStreamResponse = MediaStream::create('my-media.zip')
        ->addMedia(Media::find(1))
        ->addMedia(Media::find(2));

    expect($zipStreamResponse->getMediaItems()->count())->toEqual(2);
});

test('keyed media collections preserve order and duplicate items', function () {
    $first = Media::findOrFail(1);
    $second = Media::findOrFail(2);
    $third = Media::findOrFail(3);

    $stream = MediaStream::create('my-media.zip')
        ->addMedia($first, collect([9 => $third, 3 => $second, 5 => $third]), [$first]);

    expect($stream->getMediaItems()->all())->toBe([$first, $third, $second, $third, $first]);
});

test('an invalid media collection does not partially add items', function () {
    $stream = MediaStream::create('my-media.zip');
    $media = Media::findOrFail(1);

    expect(fn () => $stream->addMedia($media, collect([$media, null])))->toThrow(TypeError::class);
    expect($stream->getMediaItems()->all())->toBe([]);
});

test('an array of media can be added to it', function () {
    $zipStreamResponse = MediaStream::create('my-media.zip')
        ->addMedia([Media::find(1), Media::find(2)]);

    expect($zipStreamResponse->getMediaItems()->count())->toEqual(2);
});

test('media with zip file folder prefix property saved in correct zip folder', function () {
    $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withCustomProperties([
            'zip_filename_prefix' => 'folder/subfolder/',
        ])
        ->toMediaCollection();

    $zipStreamResponse = MediaStream::create('my-media.zip')->addMedia(Media::all());

    ob_start();
    @$zipStreamResponse->toResponse(request())->sendContent();
    $content = ob_get_contents();
    ob_end_clean();

    $temporaryDirectory = (new TemporaryDirectory)->create();
    file_put_contents($temporaryDirectory->path('response.zip'), $content);

    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), 'test (2).jpg');

    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), 'folder/subfolder/test.jpg');
});

test('media with zip file folder prefix property saved in correct zip folder and correct suffix', function () {
    foreach (range(1, 2) as $i) {
        $this->testModel
            ->addMedia($this->getTestJpg())
            ->preservingOriginal()
            ->toMediaCollection();
    }

    foreach (range(1, 2) as $i) {
        $this->testModel
            ->addMedia($this->getTestJpg())
            ->preservingOriginal()
            ->withCustomProperties([
                'zip_filename_prefix' => 'folder/subfolder/',
            ])
            ->toMediaCollection();
    }

    $zipStreamResponse = MediaStream::create('my-media.zip')->addMedia(Media::all());

    ob_start();
    @$zipStreamResponse->toResponse(request())->sendContent();
    $content = ob_get_contents();
    ob_end_clean();

    $temporaryDirectory = (new TemporaryDirectory)->create();
    file_put_contents($temporaryDirectory->path('response.zip'), $content);

    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), 'test.jpg');
    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), 'test (1).jpg');
    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), 'test (2).jpg');

    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), 'folder/subfolder/test.jpg');
    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), 'folder/subfolder/test (1).jpg');
});

test('path traversal sequences in the zip file prefix property are stripped', function () {
    $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withCustomProperties([
            'zip_filename_prefix' => '../../../etc/cron.d/',
        ])
        ->toMediaCollection();

    $zipStreamResponse = MediaStream::create('my-media.zip')->addMedia(Media::all());

    ob_start();
    @$zipStreamResponse->toResponse(request())->sendContent();
    $content = ob_get_contents();
    ob_end_clean();

    $temporaryDirectory = (new TemporaryDirectory)->create();
    file_put_contents($temporaryDirectory->path('response.zip'), $content);

    $this->assertFileDoesntExistsInZip($temporaryDirectory->path('response.zip'), '../../../etc/cron.d/test.jpg');
    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), 'etc/cron.d/test.jpg');
});

test('media with zip file prefix property saved with correct prefix', function () {
    $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withCustomProperties([
            'zip_filename_prefix' => 'just_a_string_prefix ',
        ])
        ->toMediaCollection();

    $zipStreamResponse = MediaStream::create('my-media.zip')->addMedia(Media::all());

    ob_start();
    @$zipStreamResponse->toResponse(request())->sendContent();
    $content = ob_get_contents();
    ob_end_clean();
    $temporaryDirectory = (new TemporaryDirectory)->create();
    file_put_contents($temporaryDirectory->path('response.zip'), $content);

    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), 'just_a_string_prefix test.jpg');
});

it('does not add a trailing dot when suffixing files without an extension', function (string $prefix) {
    foreach (range(1, 3) as $index) {
        $this->testModel
            ->addMedia($this->getTestFilesDirectory('test'))
            ->preservingOriginal()
            ->withCustomProperties(['zip_filename_prefix' => $prefix])
            ->toMediaCollection('files');
    }

    $zipStreamResponse = MediaStream::create('my-media.zip')
        ->addMedia($this->testModel->getMedia('files'));

    ob_start();
    @$zipStreamResponse->toResponse(request())->sendContent();
    $content = ob_get_contents();
    ob_end_clean();

    $temporaryDirectory = (new TemporaryDirectory)->create();
    file_put_contents($temporaryDirectory->path('response.zip'), $content);

    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), "{$prefix}test");
    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), "{$prefix}test (1)");
    $this->assertFileExistsInZipRecognizeFolder($temporaryDirectory->path('response.zip'), "{$prefix}test (2)");
    $this->assertFileDoesntExistsInZip($temporaryDirectory->path('response.zip'), 'test (1).');
    $this->assertFileDoesntExistsInZip($temporaryDirectory->path('response.zip'), 'test (2).');
})->with(['root' => '', 'nested folder' => 'folder/subfolder/']);
