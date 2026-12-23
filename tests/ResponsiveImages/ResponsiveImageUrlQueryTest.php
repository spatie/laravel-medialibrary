<?php

use Carbon\Carbon;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\ResponsiveImages\ResponsiveImage;
use Spatie\MediaLibrary\Tests\TestSupport\UrlGenerators\TestCdnUrlGenerator;

it('keeps responsive image filenames before directory url query strings', function (string $query, bool $versioned, string $generator, string $fileName, string $encodedFileName) {
    config()->set('media-library.version_urls', $versioned);

    $media = new Media;
    $media->id = 123;
    $media->disk = 'public';
    $media->conversions_disk = 'public';
    $media->updated_at = Carbon::createFromTimestampUTC(1700000000);

    if ($generator === 'custom') {
        $urlGenerator = new class(app('config')) extends TestCdnUrlGenerator
        {
            public function getResponsiveImagesDirectoryUrl(): string
            {
                return parent::getResponsiveImagesDirectoryUrl().config('test.responsive_query');
            }
        };

        config()->set('test.responsive_query', $query);
        config()->set('media-library.url_generator', $urlGenerator::class);
    } else {
        $directoryUrl = 'https://cdn.test/123/responsive-images/';

        if ($generator === 'default without trailing slash') {
            $directoryUrl = rtrim($directoryUrl, '/');
        }

        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('url')
            ->once()
            ->with('123/responsive-images/')
            ->andReturn($directoryUrl.$query);

        Storage::shouldReceive('disk')->with('public')->once()->andReturn($disk);
    }

    $expected = 'https://cdn.test/123/responsive-images/'.$encodedFileName.$query;

    if ($versioned) {
        $expected .= ($query === '' ? '?' : '&').'v=1700000000';
    }

    expect((new ResponsiveImage($fileName, $media))->url())->toBe($expected);
})->with([
    'without a query' => '',
    'with a query' => '?download=1&label=a%2Fb',
    'empty query' => '?',
    'opaque CDN query' => '?token=abc+def%2f%2B%3D&token=second&flag&empty=&redirect=/path/',
])->with([false, true])->with(['default', 'default without trailing slash', 'custom'])->with([
    'plain filename' => ['test___media_library_original_100_100.jpg', 'test___media_library_original_100_100.jpg'],
    'encoded filename' => ['tést %20___media_library_original_100_100.jpg', 't%C3%A9st%20%2520___media_library_original_100_100.jpg'],
]);
