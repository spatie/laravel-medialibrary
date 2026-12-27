<?php

use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\Support\PathGenerator\DefaultPathGenerator;
use Spatie\MediaLibrary\Support\UrlGenerator\DefaultUrlGenerator;

beforeEach(function () {
    $this->config = app('config');

    $this->media = $this->testModelWithConversion->addMedia($this->getTestPng())->toMediaCollection();

    $this->conversion = ConversionCollection::createForMedia($this->media)->getByName('thumb');

    $this->conversionKeepingOriginalImageFormat = ConversionCollection::createForMedia($this->media)->getByName('keep_original_format');

    $this->urlGenerator = new DefaultUrlGenerator($this->config);
    $this->pathGenerator = new DefaultPathGenerator;

    $this->urlGenerator
        ->setMedia($this->media)
        ->setConversion($this->conversion)
        ->setPathGenerator($this->pathGenerator);
});

it('can get the path relative to the root of media folder', function () {
    $pathRelativeToRoot = $this->media->id.'/conversions/test-'.$this->conversion->getName().'.jpg';

    expect($this->urlGenerator->getPathRelativeToRoot())->toEqual($pathRelativeToRoot);
});

it('can get the path relative to the root of media folder when keeping the original image format', function () {
    $this->urlGenerator->setConversion($this->conversionKeepingOriginalImageFormat);

    $pathRelativeToRoot = $this->media->id
        .'/conversions/'.
        'test-'.$this->conversionKeepingOriginalImageFormat->getName()
        .'.png';

    expect($this->urlGenerator->getPathRelativeToRoot())->toEqual($pathRelativeToRoot);
});

it('appends a version string when versioning is enabled', function () {
    config()->set('media-library.version_urls', true);

    $url = '/media/'.$this->media->id.'/conversions/test-'.$this->conversion->getName().'.jpg?v='.$this->media->updated_at->timestamp;

    expect($this->urlGenerator->getUrl())->toEqual($url);

    config()->set('media-library.version_urls', false);

    $url = '/media/'.$this->media->id.'/conversions/test-'.$this->conversion->getName().'.jpg';

    expect($this->urlGenerator->getUrl())->toEqual($url);
});

it('can get the responsive images directory url', function () {
    $this->config->set('filesystems.disks.public.url', 'http://localhost/media/');

    expect($this->urlGenerator->getResponsiveImagesDirectoryUrl())->toEqual('/media/1/responsive-images/');
});

it('preserves custom disk resolution for responsive image urls', function (bool $forConversion) {
    $urlGenerator = new class($this->config) extends DefaultUrlGenerator
    {
        protected function getDiskName(): string
        {
            return 'secondMediaDisk';
        }
    };

    $urlGenerator->setMedia($this->media)->setPathGenerator($this->pathGenerator);

    if ($forConversion) {
        $urlGenerator->setConversion($this->conversion);
    }

    expect($urlGenerator->getResponsiveImagesDirectoryUrl())->toBe('/media2/1/responsive-images/');
})->with([false, true]);

it('correctly encodes percent signs in filenames when getting url', function () {
    $media = $this->testModel->addMedia($this->getTestFilesDirectory('test_.jpg'))
        ->usingFileName('IMG_5405%20copy.jpg')
        ->toMediaCollection();

    expect($media->getUrl())->toContain('IMG_5405%2520copy.jpg');
    expect($media->getPath())->toContain('IMG_5405%20copy.jpg');
});

it('correctly encodes percent signs in filenames when the s3 disk has a custom url', function () {
    config()->set('filesystems.disks.s3_disk', [
        'driver' => 's3',
        'key' => 'test',
        'secret' => 'test',
        'region' => 'test',
        'bucket' => 'test',
        'url' => 'https://cdn.example.com',
    ]);

    $media = $this->testModelWithConversion->addMedia($this->getTestJpg())
        ->usingFileName('IMG_5405%20copy.jpg')
        ->toMediaCollection();

    $media->disk = 's3_disk';
    $media->conversions_disk = 's3_disk';

    expect($media->getUrl())->toEqual("https://cdn.example.com/{$media->id}/IMG_5405%2520copy.jpg");
    expect($media->getUrl('thumb'))->toEqual("https://cdn.example.com/{$media->id}/conversions/IMG_5405%2520copy-thumb.jpg");
});
