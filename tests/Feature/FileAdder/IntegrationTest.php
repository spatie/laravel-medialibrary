<?php

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToWriteFile;
use Spatie\Image\Enums\BorderType;
use Spatie\MediaLibrary\Conversions\ImageGenerators\ImageGeneratorFactory;
use Spatie\MediaLibrary\Downloaders\HttpFacadeDownloader;
use Spatie\MediaLibrary\MediaCollections\Exceptions\DiskCannotBeAccessed;
use Spatie\MediaLibrary\MediaCollections\Exceptions\DiskDoesNotExist;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileDoesNotExist;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsNotValid;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsTooBig;
use Spatie\MediaLibrary\MediaCollections\Exceptions\InvalidBase64Data;
use Spatie\MediaLibrary\MediaCollections\Exceptions\InvalidUrl;
use Spatie\MediaLibrary\MediaCollections\Exceptions\MimeTypeNotAllowed;
use Spatie\MediaLibrary\MediaCollections\Exceptions\RequestDoesNotHaveFile;
use Spatie\MediaLibrary\MediaCollections\Exceptions\UnknownType;
use Spatie\MediaLibrary\MediaCollections\Exceptions\UnreachableUrl;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Tests\TestSupport\PrefixOriginalFileNamer;
use Spatie\MediaLibrary\Tests\TestSupport\RenameOriginalFileNamer;
use Spatie\MediaLibrary\Tests\TestSupport\TestModels\TestModel;

it('can add an file to the default collection', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->toMediaCollection();

    expect($media->collection_name)->toEqual('default');
});

test('to media collection has an alias called to media library', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->toMediaLibrary();

    expect($media->collection_name)->toEqual('default');
});

it('will throw an exception when adding a non existing file', function () {
    $this->expectException(FileDoesNotExist::class);

    $this->testModel
        ->addMedia('this-file-does-not-exist.jpg')
        ->toMediaCollection();
});

it('can set the name of the media', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->toMediaCollection();

    expect($media->name)->toEqual('test');
});

it('can add a file to a named collection', function () {
    $collectionName = 'images';

    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->toMediaCollection($collectionName);

    expect($media->collection_name)->toEqual($collectionName);
});

it('can move the original file to the media library', function () {
    $testFile = $this->getTestJpg();

    $media = $this->testModel
        ->addMedia($testFile)
        ->toMediaCollection();

    $this->assertFileDoesNotExist($testFile);
    $this->assertFileExists($this->getMediaDirectory($media->id.'/'.$media->file_name));
});

it('can copy the original file to the media library', function () {
    $testFile = $this->getTestJpg();

    $media = $this->testModel
        ->copyMedia($testFile)
        ->toMediaCollection('images');

    expect($testFile)->toBeFile();
    $this->assertFileExists($this->getMediaDirectory($media->id.'/'.$media->file_name));
});

it('can handle a file without an extension', function () {
    $media = $this->testModel
        ->addMedia($this->getTestFilesDirectory('test'))
        ->toMediaCollection();

    expect($media->name)->toEqual('test');

    expect($media->file_name)->toEqual('test');

    expect($media->getUrl())->toEqual("/media/{$media->id}/test");

    expect($this->getMediaDirectory("/{$media->id}/test"))->toBeFile();
});

it('can handle an image file without an extension', function () {
    $media = $this->testModel
        ->addMedia($this->getTestFilesDirectory('image'))
        ->toMediaCollection();

    expect($media->type)->toEqual('image');
});

it('can handle a non image and non pdf file', function () {
    $media = $this->testModel
        ->addMedia($this->getTestFilesDirectory('test.txt'))
        ->toMediaCollection();

    expect($media->name)->toEqual('test');

    expect($media->file_name)->toEqual('test.txt');

    expect($media->getUrl())->toEqual("/media/{$media->id}/test.txt");

    expect($this->getMediaDirectory("/{$media->id}/test.txt"))->toBeFile();
});

it('can add an upload to the media library', function () {
    $uploadedFile = new UploadedFile(
        $this->getTestFilesDirectory('test.jpg'),
        'alternativename.jpg',
        'image/jpeg',
        test: true
    );

    $media = $this->testModel
        ->addMedia($uploadedFile)
        ->toMediaCollection();

    expect($media->name)->toEqual('alternativename');
    $this->assertFileExists($this->getMediaDirectory($media->id.'/'.$media->file_name));
});

it('does not accept an invalid uploaded file', function () {
    // An UploadedFile that did not come through PHP's upload handling is not valid
    // and must be rejected without touching the file it references.
    $file = $this->getTestFilesDirectory('test.jpg');
    $contentsBefore = file_get_contents($file);

    $invalidUpload = new UploadedFile($file, 'a.jpg', 'image/jpeg', null, test: false);
    expect($invalidUpload->isValid())->toBeFalse();

    expect(fn () => $this->testModel->addMedia($invalidUpload)->toMediaCollection())
        ->toThrow(FileIsNotValid::class);

    expect($file)->toBeFile()
        ->and(file_get_contents($file))->toBe($contentsBefore);
});

it('can add an upload to the media library from the current request', function () {
    app()['router']->get('/upload', function () {
        $media = $this->testModel
            ->addMediaFromRequest('file')
            ->toMediaCollection();

        expect($media->name)->toEqual('alternativename');
        $this->assertFileExists($this->getMediaDirectory($media->id.'/'.$media->file_name));
    });

    $fileUpload = new UploadedFile(
        $this->getTestFilesDirectory('test.jpg'),
        'alternativename.jpg',
        'image/jpeg',
        test: true
    );

    $this->withoutExceptionHandling();

    $result = $this->call('get', 'upload', [], [], ['file' => $fileUpload]);

    expect($result->getStatusCode())->toEqual(200);
});

it('can add multiple uploads to the media library from the current request', function () {
    app()['router']->get('/upload', function () {
        $fileAdders = collect(
            $this->testModel
                ->addMultipleMediaFromRequest(['file-1', 'file-2'])
        );

        $fileAdders->each(function ($fileAdder) {
            $media = $fileAdder->toMediaCollection();

            expect($media->name)->toEqual('alternativename');
            $this->assertFileExists($this->getMediaDirectory($media->id.'/'.$media->file_name));
        });

        expect($fileAdders)->toHaveCount(2);
    });

    $uploadedFiles = [
        'file-1' => new UploadedFile(
            $this->getTestJpg(),
            'alternativename.jpg',
            'image/jpeg',
            test: true
        ),
        'file-2' => new UploadedFile(
            $this->getTestSvg(),
            'alternativename.svg',
            'image/svg',
            test: true
        ),
    ];

    $result = $this->call('get', 'upload', [], [], $uploadedFiles);

    expect($result->getStatusCode())->toEqual(200);
});

it('can add handle file keys that contain an array to the media library from the current request', function () {
    app()['router']->get('/upload', function () {
        $fileAdders = collect(
            $this->testModel->addAllMediaFromRequest()
        );

        $fileAdders->each(function ($fileAdder) {
            $fileAdder = is_array($fileAdder) ? $fileAdder : [$fileAdder];

            foreach ($fileAdder as $item) {
                $media = $item->toMediaCollection();

                expect($media->name)->toEqual('alternativename');
                $this->assertFileExists($this->getMediaDirectory($media->id.'/'.$media->file_name));
            }
        });

        expect($fileAdders)->toHaveCount(4);
    });

    $uploadedFiles = [
        'file-1' => new UploadedFile(
            $this->getTestJpg(),
            'alternativename.jpg',
            'image/jpeg',
            test: true
        ),
        'file-2' => new UploadedFile(
            $this->getTestSvg(),
            'alternativename.svg',
            'image/svg',
            test: true
        ),
        'medias' => [
            new UploadedFile(
                $this->getTestPng(),
                'alternativename.png',
                'image/png',
                test: true
            ),
            new UploadedFile(
                $this->getTestWebm(),
                'alternativename.webm',
                'video/webm',
                test: true
            ),
        ],
    ];

    $result = $this->call('get', 'upload', [], [], $uploadedFiles);

    expect($result->getStatusCode())->toEqual(200);
});

it('will throw an exception when trying to add a non existing key from a request', function () {
    app()['router']->get('/upload', function () {
        $exceptionWasThrown = false;

        try {
            $this->testModel
                ->addMediaFromRequest('non existing key')
                ->toMediaCollection();
        } catch (RequestDoesNotHaveFile) {
            $exceptionWasThrown = true;
        }

        expect($exceptionWasThrown)->toBeTrue();
    });

    $this->call('get', 'upload');
});

it('can add a remote file to the media library', function () {
    $url = 'https://spatie.be/docs/laravel-medialibrary/v9/images/header.jpg';

    $media = $this->testModel
        ->addMediaFromUrl($url)
        ->toMediaCollection();

    expect($media->name)->toEqual('header');
    expect($this->getMediaDirectory("{$media->id}/header.jpg"))->toBeFile();
});

it('will not add local files when an url is expected', function () {
    $this->expectException(InvalidUrl::class);

    $this->testModel
        ->addMediaFromUrl(__FILE__)
        ->toMediaCollection();
});

it('can add a file from a separate disk to the media library', function () {
    Storage::disk('secondMediaDisk')->put('tmp/test.jpg', file_get_contents($this->getTestJpg()));

    $media = $this->testModel
        ->addMediaFromDisk('tmp/test.jpg', 'secondMediaDisk')
        ->toMediaCollection();

    expect($this->getMediaDirectory("{$media->id}/test.jpg"))->toBeFile();
});

it('sanitizes and names a file from a disk exactly once', function (string $method) {
    config()->set('media-library.file_namer', PrefixOriginalFileNamer::class);
    $contents = file_get_contents($this->getTestJpg());
    Storage::disk('secondMediaDisk')->put('tmp/test.jpg', $contents);

    $media = $this->testModel
        ->addMediaFromDisk('tmp/test.jpg', 'secondMediaDisk')
        ->sanitizingFileName(fn (string $fileName) => 'clean-'.$fileName)
        ->{$method}();

    expect($media->file_name)->toBe('named-clean-test.jpg');
    expect(Storage::disk('public')->get("{$media->id}/named-clean-test.jpg"))->toBe($contents);
})->with(['toMediaCollection', 'toMediaCollectionFromRemote']);

it('can set the order when adding a file from a disk', function (int $order) {
    Storage::disk('secondMediaDisk')->put('tmp/test.jpg', file_get_contents($this->getTestJpg()));

    $media = $this->testModel
        ->addMediaFromDisk('tmp/test.jpg', 'secondMediaDisk')
        ->setOrder($order)
        ->toMediaCollection();

    expect($media->order_column)->toBe($order);
    expect($media->fresh()->order_column)->toBe($order);
})->with([10, 0]);

it('can natively copy a remote file from the same disk to the media library', function (bool $preserveOriginal) {
    $contents = file_get_contents($this->getTestJpg());
    Storage::disk('public')->put('tmp/test.jpg', $contents);
    expect($this->getMediaDirectory('tmp/test.jpg'))->toBeFile();

    $media = $this->testModel
        ->addMediaFromDisk('tmp/test.jpg', 'public')
        ->preservingOriginal($preserveOriginal)
        ->toMediaCollection();

    expect(Media::count())->toBe(1);
    expect(Storage::disk('public')->get("{$media->id}/test.jpg"))->toBe($contents);
    expect(Storage::disk('public')->exists('tmp/test.jpg'))->toBe($preserveOriginal);

    if ($preserveOriginal) {
        expect(Storage::disk('public')->get('tmp/test.jpg'))->toBe($contents);
    }
})->with([false, true]);

it('can add a remote file with a space in the name to the media library', function () {
    $url = 'http://spatie.github.io/laravel-medialibrary/tests/TestSupport/testfiles/test%20with%20space.jpg';

    $media = $this->testModel
        ->addMediaFromUrl($url)
        ->toMediaCollection();

    expect($this->getMediaDirectory("{$media->id}/test-with-space.jpg"))->toBeFile();
});

it('does not let an encoded path in a remote url escape the media directory', function () {
    config()->set('media-library.media_downloader', HttpFacadeDownloader::class);

    $bytes = file_get_contents($this->getTestJpg());

    Http::fake(['*' => Http::response($bytes, 200, ['Content-Type' => 'image/jpeg'])]);

    $url = 'https://example.com/uploads%2F..%2F..%2Fevil.jpg';

    $media = $this->testModel
        ->addMediaFromUrl($url)
        ->toMediaCollection();

    expect($media->file_name)->not->toContain('/');
    expect($media->file_name)->toEqual('evil.jpg');
    expect($this->getMediaDirectory("{$media->id}/evil.jpg"))->toBeFile();
});

it('will thrown an exception when a remote file could not be added', function () {
    $url = 'https://docs.spatie.be/images/medialibrary/thisonedoesnotexist.jpg';

    $this->expectException(UnreachableUrl::class);

    $this->testModel
        ->addMediaFromUrl($url)
        ->toMediaCollection();
});

it('will throw an exception when a remote file has an invalid mime type', function () {
    $url = 'https://spatie.be/docs/laravel-medialibrary/v9/images/header.jpg';

    $this->expectException(MimeTypeNotAllowed::class);

    $this->testModel
        ->addMediaFromUrl($url, ['image/png'])
        ->toMediaCollection();
});

it('can rename the media before it gets added', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->usingName('othername')
        ->toMediaCollection();

    expect($media->name)->toEqual('othername');
    $this->assertFileExists($this->getMediaDirectory($media->id.'/test.jpg'));
});

it('can rename the file before it gets added', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->usingFileName('othertest.jpg')
        ->toMediaCollection();

    expect($media->name)->toEqual('test');
    $this->assertFileExists($this->getMediaDirectory($media->id.'/othertest.jpg'));
});

it('will remove strange characters from the file name', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->usingFileName('other#test.jpg')
        ->toMediaCollection();

    expect($media->name)->toEqual('test');
    $this->assertFileExists($this->getMediaDirectory($media->id.'/other-test.jpg'));
});

it('will sanitize the file name using callable', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->sanitizingFileName(fn ($fileName) => 'new_file_name.jpg')
        ->toMediaCollection();

    expect($media->name)->toEqual('test');
    $this->assertFileExists($this->getMediaDirectory($media->id.'/new_file_name.jpg'));
});

test('the file name can be modified using a file namer', function () {
    config()->set('media-library.file_namer', RenameOriginalFileNamer::class);

    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->toMediaCollection();

    expect($media->name)->toEqual('test');
    $this->assertFileExists($this->getMediaDirectory($media->id.'/renamed_original_file.jpg'));
});

test('the file name can be modified using custom sanitizing and default file namer', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->usingFileName('other/otherFileName.jpg')
        ->sanitizingFileName(fn ($fileName) => strtolower(str_replace(['#', '\\', ' '], '-', $fileName)))
        ->toMediaCollection();

    expect($media->name)->toEqual('test');
    $this->assertFileExists($this->getMediaDirectory($media->id.'/other/otherfilename.jpg'));
});

test('the file name can be modified using custom sanitizing and default file namer and especial chars', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->usingFileName('other/[0]-{0}-(0)-otherFile.Name.jpg')
        ->sanitizingFileName(fn ($fileName) => strtolower(str_replace(['#', '\\', ' '], '-', $fileName)))
        ->toMediaCollection();

    expect($media->name)->toEqual('test');
    $this->assertFileExists($this->getMediaDirectory($media->id.'/other/[0]-{0}-(0)-otherfile.name.jpg'));
});

it('can save media in the right order', function () {
    $media = [];
    foreach (range(0, 5) as $index) {
        $media[] = $this->testModel
            ->addMedia($this->getTestJpg())
            ->preservingOriginal()
            ->toMediaCollection();

        expect($media[$index]->order_column)->toEqual($index + 1);
    }
});

it('can add properties to the saved media', function () {
    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withProperties(['name' => 'testName'])
        ->toMediaCollection();

    expect($media->name)->toEqual('testName');

    $media = $this->testModel
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withAttributes(['name' => 'testName'])
        ->toMediaCollection();

    expect($media->name)->toEqual('testName');
});

it('can add manipulations to the saved media', function () {
    $media = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withManipulations(['thumb' => ['width' => ['10']]])
        ->toMediaCollection();

    expect($media->manipulations['thumb']['width'])->toEqual(['10']);
});

it('can add manipulations with parameters of type Enum to the saved media', function () {
    $media = $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->preservingOriginal()
        ->withManipulations(['thumb' => [
            'background' => ['color' => 'ffffff'],
            'border' => ['width' => 15, 'type' => BorderType::Shrink, 'color' => '000000'],
        ],
        ])
        ->toMediaCollection();
})->throwsNoExceptions();

it('can add file to model with morph map', function () {
    $media = $this->testModelWithMorphMap
        ->addMedia($this->getTestJpg())
        ->toMediaCollection();

    expect($media->model_type)->toEqual($this->testModelWithMorphMap->getMorphClass());
});

it('will throw an exception when setting the file to a wrong type', function () {
    $wrongType = [];

    $this->expectException(UnknownType::class);

    $this->testModel
        ->addMedia($this->getTestJpg())
        ->setFile($wrongType);
});

it('will throw an exception when adding a file that is too big', function () {
    config()->set('media-library.max_file_size', 1);

    $this->expectException(FileIsTooBig::class);

    $this->testModel
        ->addMedia($this->getTestJpg())
        ->toMediaCollection();
});

it('will throw an exception when adding a file to a non existing disk', function () {
    $this->expectException(DiskDoesNotExist::class);

    $this->testModel
        ->addMedia($this->getTestJpg())
        ->toMediaCollection('images', 'non-existing-disk');
});

it('can add a base64 encoded file to the media library', function () {
    $testFile = $this->getTestJpg();
    $testBase64Data = base64_encode(file_get_contents($testFile));

    $media = $this->testModel
        ->addMediaFromBase64($testBase64Data)
        ->toMediaCollection();

    $this->assertFileExists($this->getMediaDirectory($media->id.'/'.$media->file_name));
});

test('a string can be accepted to be added to the media library', function () {
    $string = 'test123';

    $media = $this->testModel
        ->addMediaFromString($string)
        ->toMediaCollection();

    expect(file_get_contents($media->getPath()))->toEqual($string);
});

test('a stream can be accepted to be added to the media library', function () {
    $string = 'test123';
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, $string);
    rewind($stream);

    $media = $this->testModel
        ->addMediaFromStream($stream)
        ->toMediaCollection();

    expect(file_get_contents($media->getPath()))->toEqual($string);
});

it('can add data uri prefixed base64 encoded file to the medialibrary', function () {
    $testFile = $this->getTestJpg();
    $testBase64Data = 'data:image/jpg;base64,'.base64_encode(file_get_contents($testFile));

    $media = $this->testModel
        ->addMediaFromBase64($testBase64Data)
        ->toMediaCollection();

    $this->assertFileExists($this->getMediaDirectory($media->id.'/'.$media->file_name));
});

it('can add a data uri with parameters before the base64 marker', function (string $prefix) {
    $media = $this->testModel
        ->addMediaFromBase64($prefix.base64_encode('hello'))
        ->usingFileName('hello.txt')
        ->toMediaCollection();

    expect(file_get_contents($media->getPath()))->toEqual('hello');
})->with([
    'data:text/plain;charset=utf-8;base64,',
    'data:audio/webm;codecs=opus;base64,',
    'data:video/webm;codecs=vp9,opus;base64,',
]);

it('will throw an exception when adding invalid base64 data', function () {
    $testFile = $this->getTestJpg();
    $invalidBase64Data = file_get_contents($testFile);

    $this->expectException(InvalidBase64Data::class);

    $this->testModel
        ->addMediaFromBase64($invalidBase64Data)
        ->toMediaCollection();
});

it('will throw an exception when adding malformed base64 data uris', function (string $dataUri) {
    $this->expectException(InvalidBase64Data::class);

    $this->testModel->addMediaFromBase64($dataUri)->toMediaCollection();
})->with([
    'missing comma' => 'data:text/plain;charset=utf-8;base64',
    'space before comma' => 'data:text/plain;charset=utf-8;base64 ,aGVsbG8=',
    'invalid alphabet' => 'data:text/plain;charset=utf-8;base64,aGVsbG8!',
    'missing padding' => 'data:text/plain;charset=utf-8;base64,aGVsbG8',
    'noncanonical padding bits' => 'data:text/plain;charset=utf-8;base64,aGVsbG9=',
    'whitespace in payload' => "data:text/plain;charset=utf-8;base64,aGVs\nbG8=",
    'trailing semicolon' => 'data:text/plain;base64,aGVsbG8=;ignored',
    'trailing comma' => 'data:text/plain;base64,aGVsbG8=,ignored',
    'repeated marker' => 'data:text/plain;base64,aGVsbG8=;base64,aGVsbG8=',
]);

it('will throw an exception when adding invalid base64 mime type', function () {
    $testFile = $this->getTestJpg();
    $testBase64Data = base64_encode(file_get_contents($testFile));

    $this->expectException(MimeTypeNotAllowed::class);

    $this->testModel
        ->addMediaFromBase64($testBase64Data, ['image/png'])
        ->toMediaCollection();
});

it('can add files on an unsaved model even if not preserving the original', function () {
    $this->testUnsavedModel->name = 'test';

    $this->testUnsavedModel->addMedia($this->getTestJpg())->toMediaCollection();

    $this->testUnsavedModel->addMedia($this->getTestPdf())->toMediaCollection();

    $this->testUnsavedModel->save();

    $media = $this->testUnsavedModel->getMedia();

    expect($media)->toHaveCount(2);
});

it('can add an upload to the media library using dot notation', function () {
    app()['router']->get('/upload', function () {
        $media = $this->testModel
            ->addMediaFromRequest('file.name')
            ->toMediaCollection();

        expect($media->name)->toEqual('alternativename');
        $this->assertFileExists($this->getMediaDirectory($media->id.'/'.$media->file_name));
    });

    $fileUpload = new UploadedFile(
        $this->getTestFilesDirectory('test.jpg'),
        'alternativename.jpg',
        'image/jpeg',
        test: true
    );

    $result = $this->call('get', 'upload', [], [], ['file' => ['name' => $fileUpload]]);

    expect($result->getStatusCode())->toEqual(200);
});

it('will throw an exception and revert database when file cannot be added', function () {
    $this->testModel
        ->addMedia($this->getTestPng())
        ->toMediaCollection();

    expect(Media::count())->toBe(1);

    config()->set('filesystems.disks.invalid_disk', [
        'driver' => 's3',
        'secret' => 'test',
        'key' => 'test',
        'region' => 'test',
        'bucket' => 'test',
    ]);

    expect(
        fn () => $this->testModel
            ->addMedia($this->getTestJpg())
            ->toMediaCollection('default', 'invalid_disk')
    )->toThrow(DiskCannotBeAccessed::class);

    expect(Media::count())->toBe(1);
});

it('will throw an exception and revert database when file cannot be added and model uses softdeletes', function () {
    $testModelClass = new class extends TestModel
    {
        use SoftDeletes;
    };

    /** @var TestModel $testModel */
    $testModel = $testModelClass::find($this->testModel->id);

    $testModel
        ->addMedia($this->getTestPng())
        ->toMediaCollection();

    expect(Media::count())->toBe(1);

    config()->set('filesystems.disks.invalid_disk', [
        'driver' => 's3',
        'secret' => 'test',
        'key' => 'test',
        'region' => 'test',
        'bucket' => 'test',
    ]);

    expect(
        fn () => $testModel
            ->addMedia($this->getTestJpg())
            ->toMediaCollection('default', 'invalid_disk')
    )->toThrow(DiskCannotBeAccessed::class);

    expect(Media::count())->toBe(1);
});

it('will throw an exception, revert database and keep the source file when copying on the same disk fails', function (bool $preserveOriginal) {
    $existingMedia = $this->testModel->addMedia($this->getTestPng())->toMediaCollection();
    $existingContents = Storage::disk('public')->get($existingMedia->getPathRelativeToRoot());
    $contents = file_get_contents($this->getTestJpg());
    $disk = Storage::disk('public');
    $disk->put('tmp/test.jpg', $contents);
    $disk->makeDirectory(($existingMedia->id + 1).'/test.jpg');

    expect(
        fn () => $this->testModel
            ->addMediaFromDisk('tmp/test.jpg', 'public')
            ->preservingOriginal($preserveOriginal)
            ->toMediaCollection()
    )->toThrow(DiskCannotBeAccessed::class);

    expect(Media::pluck('id')->all())->toBe([$existingMedia->id]);
    expect($disk->get('tmp/test.jpg'))->toBe($contents);
    expect($disk->get($existingMedia->getPathRelativeToRoot()))->toBe($existingContents);
    expect($disk->allFiles())->toEqualCanonicalizing([
        $existingMedia->getPathRelativeToRoot(),
        'tmp/test.jpg',
    ]);
})->with([false, true]);

it('will rethrow the storage exception, revert database and keep the source file when storing the file throws', function (string $source, bool $diskThrows, string $exceptionClass) {
    $existingMedia = $this->testModel->addMedia($this->getTestPng())->toMediaCollection();
    $existingContents = Storage::disk('public')->get($existingMedia->getPathRelativeToRoot());
    $contents = file_get_contents($this->getTestJpg());
    $localFile = $this->getTempDirectory('test.jpg');
    file_put_contents($localFile, $contents);
    Storage::disk('public')->put('tmp/test.jpg', $contents);
    Storage::disk('secondMediaDisk')->put('tmp/test.jpg', $contents);
    Storage::disk('public')->makeDirectory(($existingMedia->id + 1).'/test.jpg');

    config()->set('filesystems.disks.public.throw', $diskThrows);
    Storage::forgetDisk('public');

    $fileAdder = $source === 'local'
        ? $this->testModel->addMedia($localFile)
        : $this->testModel->addMediaFromDisk('tmp/test.jpg', $source);

    expect(fn () => $fileAdder->toMediaCollection())->toThrow($exceptionClass);

    expect(Media::pluck('id')->all())->toBe([$existingMedia->id]);
    expect(file_get_contents($localFile))->toBe($contents);
    expect(Storage::disk('public')->get('tmp/test.jpg'))->toBe($contents);
    expect(Storage::disk('secondMediaDisk')->get('tmp/test.jpg'))->toBe($contents);
    expect(Storage::disk('public')->get($existingMedia->getPathRelativeToRoot()))->toBe($existingContents);
    expect(Storage::disk('public')->allFiles())->toEqualCanonicalizing([
        $existingMedia->getPathRelativeToRoot(),
        'tmp/test.jpg',
    ]);
})->with([
    'local file on a disk that throws' => ['local', true, UnableToWriteFile::class],
    'same disk that throws' => ['public', true, UnableToCopyFile::class],
    'separate disk' => ['secondMediaDisk', false, UnableToWriteFile::class],
    'separate disk that throws' => ['secondMediaDisk', true, UnableToWriteFile::class],
]);

it('will return null instead of an ImageGeneratorFactory when mimetype is null', function () {
    expect(ImageGeneratorFactory::forMimeType(null))->toBeNull();
});

it('will return null instead of an ImageGeneratorFactory when extension is null', function () {
    expect(ImageGeneratorFactory::forExtension(null))->toBeNull();
});
