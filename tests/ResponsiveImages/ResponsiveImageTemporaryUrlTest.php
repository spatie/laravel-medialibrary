<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\Tests\TestSupport\TestCustomPathGenerator;
use Spatie\MediaLibrary\Tests\TestSupport\UrlGenerators\TestCdnUrlGenerator;
use Spatie\MediaLibrary\Tests\TestSupport\UrlGenerators\TestSecondDiskUrlGenerator;

beforeEach(function () {
    foreach (['public', 'secondMediaDisk'] as $diskName) {
        Storage::disk($diskName)->buildTemporaryUrlsUsing(
            fn (string $path, DateTimeInterface $expiration, array $options) => "https://{$diskName}.test/{$path}?expires={$expiration->getTimestamp()}&options=".http_build_query($options)
        );
    }

    $this->expiration = Carbon::create(2026, 12, 11, 14);
});

it('can get temporary responsive image urls on the conversions disk', function (string $conversionName, ?string $conversionsDisk) {
    $diskName = $conversionsDisk ?: 'public';

    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->withResponsiveImages()
        ->storingConversionsOnDisk($diskName)
        ->toMediaCollection();

    $media->updateQuietly(['conversions_disk' => $conversionsDisk]);
    $media = $media->fresh();

    $fileNames = $media->responsiveImages($conversionName)->getFilenames();

    expect($fileNames)->not->toBeEmpty();

    expect($media->getResponsiveImageTemporaryUrls($conversionName, $this->expiration, ['ResponseContentType' => 'image/jpeg']))
        ->toBe(array_map(
            fn (string $fileName) => "https://{$diskName}.test/{$media->id}/responsive-images/{$fileName}?expires={$this->expiration->getTimestamp()}&options=ResponseContentType=image%2Fjpeg",
            $fileNames,
        ));

    foreach ($fileNames as $fileName) {
        expect(Storage::disk($diskName)->exists("{$media->id}/responsive-images/{$fileName}"))->toBeTrue();
    }
})->with([
    'original' => '',
    'conversion' => 'thumb',
])->with(['secondMediaDisk', 'public', null, '']);

it('can generate the contents of a temporary srcset', function () {
    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->withResponsiveImages()
        ->toMediaCollection();

    $media = $media->fresh();

    $timestamp = $this->expiration->getTimestamp();

    expect($media->getTemporarySrcset('', $this->expiration))
        ->toStartWith(
            "https://public.test/{$media->id}/responsive-images/test___media_library_original_340_280.jpg?expires={$timestamp}&options= 340w, "
            ."https://public.test/{$media->id}/responsive-images/test___media_library_original_284_234.jpg?expires={$timestamp}&options= 284w, "
            ."https://public.test/{$media->id}/responsive-images/test___media_library_original_237_195.jpg?expires={$timestamp}&options= 237w, "
            .'data:image/svg+xml;base64,'
        )
        ->toEndWith(' 32w');

    expect($media->getTemporarySrcset('thumb', $this->expiration))
        ->toStartWith("https://public.test/{$media->id}/responsive-images/test___thumb_50_41.jpg?expires={$timestamp}&options= 50w, data:image/svg+xml;base64,");
});

it('uses the default lifetime when no expiration is passed', function () {
    config()->set('media-library.temporary_url_default_lifetime', 10);

    $this->freezeTime(function (Carbon $now) {
        $media = $this->testModelWithResponsiveImages
            ->addMedia($this->getTestJpg())
            ->withResponsiveImages()
            ->toMediaCollection();

        $expectedTimestamp = $now->copy()->addMinutes(10)->getTimestamp();

        expect($media->getResponsiveImageTemporaryUrls('thumb'))
            ->toBe(["https://public.test/{$media->id}/responsive-images/test___thumb_50_41.jpg?expires={$expectedTimestamp}&options="]);

        expect($media->getTemporarySrcset('thumb'))
            ->toStartWith("https://public.test/{$media->id}/responsive-images/test___thumb_50_41.jpg?expires={$expectedTimestamp}&options= 50w");
    });
});

it('passes the raw path of a temporary responsive image to the disk', function () {
    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->usingFileName('tést fïle.jpg')
        ->withResponsiveImages()
        ->toMediaCollection();

    expect($media->getResponsiveImageTemporaryUrls('thumb', $this->expiration))
        ->toBe(["https://public.test/{$media->id}/responsive-images/tést-fïle___thumb_50_41.jpg?expires={$this->expiration->getTimestamp()}&options="]);
});

it('uses a custom path generator for temporary responsive image urls', function () {
    config()->set('media-library.path_generator', TestCustomPathGenerator::class);

    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->withResponsiveImages()
        ->toMediaCollection();

    expect($media->getResponsiveImageTemporaryUrls('thumb', $this->expiration))
        ->toBe(["https://public.test/some_user/{$media->model_id}/custom_responsive_images/test___thumb_50_41.jpg?expires={$this->expiration->getTimestamp()}&options="]);

    expect(Storage::disk('public')->exists("some_user/{$media->model_id}/custom_responsive_images/test___thumb_50_41.jpg"))->toBeTrue();
});

it('respects custom disk resolution of the url generator for temporary responsive image urls', function (string $conversionName) {
    config()->set('media-library.url_generator', TestSecondDiskUrlGenerator::class);

    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->withResponsiveImages()
        ->toMediaCollection();

    $media = $media->fresh();

    $urls = $media->getResponsiveImageTemporaryUrls($conversionName, $this->expiration);

    expect($urls)->not->toBeEmpty();

    foreach ($urls as $url) {
        expect($url)->toStartWith("https://secondMediaDisk.test/{$media->id}/responsive-images/");
    }
})->with([
    'original' => '',
    'conversion' => 'thumb',
]);

it('uses an opt-in responsive image signer without extending the default url generator', function (bool $versioned) {
    config()->set('media-library.version_urls', $versioned);

    $urlGenerator = new class(app('config')) extends TestCdnUrlGenerator
    {
        public function getResponsiveImageTemporaryUrl(string $fileName, DateTimeInterface $expiration, array $options = []): string
        {
            return "{$this->getResponsiveImagesDirectoryUrl()}{$fileName}?expires={$expiration->getTimestamp()}&".http_build_query($options);
        }
    };

    config()->set('media-library.url_generator', $urlGenerator::class);

    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->toMediaCollection();

    $options = ['ResponseContentType' => 'image/jpeg'];
    $expectedUrl = "https://cdn.test/{$media->id}/responsive-images/test___thumb_50_41.jpg?expires={$this->expiration->getTimestamp()}&ResponseContentType=image%2Fjpeg";

    expect($media->getResponsiveImageTemporaryUrls('thumb', $this->expiration, $options))->toBe([$expectedUrl]);
    expect($media->getTemporarySrcset('thumb', $this->expiration, $options))->toStartWith("{$expectedUrl} 50w, data:image/svg+xml;base64,");
})->with([false, true]);

it('signs temporary responsive image urls on the conversions disk for url generators that do not extend the default one', function (string $conversionName, ?string $conversionsDisk) {
    config()->set('media-library.url_generator', TestCdnUrlGenerator::class);

    $diskName = $conversionsDisk ?: 'public';

    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->withResponsiveImages()
        ->storingConversionsOnDisk($diskName)
        ->toMediaCollection();

    $media->updateQuietly(['conversions_disk' => $conversionsDisk]);
    $media = $media->fresh();

    $fileNames = $media->responsiveImages($conversionName)->getFilenames();

    expect($fileNames)->not->toBeEmpty();

    expect($media->getResponsiveImageTemporaryUrls($conversionName, $this->expiration))
        ->toBe(array_map(
            fn (string $fileName) => "https://{$diskName}.test/{$media->id}/responsive-images/{$fileName}?expires={$this->expiration->getTimestamp()}&options=",
            $fileNames,
        ));

    expect($media->getResponsiveImageUrls($conversionName)[0])->toStartWith('https://cdn.test/');
})->with([
    'original' => '',
    'conversion' => 'thumb',
])->with(['secondMediaDisk', 'public', null]);

it('serves temporary responsive images from a private disk', function (string $conversionName, string $conversionsDisk, bool $versioned) {
    config()->set('media-library.version_urls', $versioned);

    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->withResponsiveImages()
        ->storingConversionsOnDisk($conversionsDisk)
        ->toMediaCollection('default', 'privateMediaDisk');

    $media = $media->fresh();

    $fileNames = $media->responsiveImages($conversionName)->getFilenames();

    expect($fileNames)->not->toBeEmpty();

    foreach ($media->getResponsiveImageUrls($conversionName) as $url) {
        $this->get($url)->assertForbidden();
    }

    foreach ($media->getResponsiveImageTemporaryUrls($conversionName, now()->addMinutes(5)) as $index => $url) {
        $response = $this->get($url);

        $response->assertOk();

        expect($response->streamedContent())
            ->toBe(Storage::disk($conversionsDisk)->get("{$media->id}/responsive-images/{$fileNames[$index]}"));
    }
})->with([
    'original' => '',
    'conversion' => 'thumb',
])->with(['privateMediaDisk', 'privateConversionsDisk'])->with([false, true]);

it('rejects tampered and expired temporary responsive image urls', function () {
    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->withResponsiveImages()
        ->toMediaCollection('default', 'privateMediaDisk');

    $url = $media->getResponsiveImageTemporaryUrls('thumb', now()->addMinutes(5))[0];

    $this->get($url)->assertOk();
    $this->get(preg_replace('/signature=[^&]+/', 'signature=invalid', $url))->assertForbidden();
    $this->get(Str::before($url, '?'))->assertForbidden();

    $this->travel(6)->minutes();

    $this->get($url)->assertForbidden();
});

it('returns no temporary responsive image urls for a conversion without responsive images', function () {
    $media = $this->testModelWithResponsiveImages
        ->addMedia($this->getTestJpg())
        ->withResponsiveImages()
        ->toMediaCollection();

    expect($media->getResponsiveImageTemporaryUrls('otherImageConversion', $this->expiration))->toBe([]);
    expect($media->getTemporarySrcset('otherImageConversion', $this->expiration))->toBe('');
});
