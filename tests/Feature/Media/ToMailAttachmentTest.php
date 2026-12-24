<?php

use Illuminate\Mail\Attachment;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Exceptions\InvalidConversion;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Tests\TestSupport\Mail\AttachmentMail;
use Spatie\MediaLibrary\Tests\TestSupport\Mail\InvalidMediaConversionAttachmentMail;
use Spatie\MediaLibrary\Tests\TestSupport\Mail\MediaConversionAttachmentMail;

beforeEach(function () {
    $this->testModelWithConversion
        ->addMedia($this->getTestJpg())
        ->toMediaCollection();
});

it('can create a mail attachment from a media', function () {
    $mailAttachment = Media::first()->toMailAttachment();

    expect($mailAttachment)->toBeInstanceOf(Attachment::class);
});

it('can send a mail with a media attached', function () {
    $mailable = new AttachmentMail(Media::first());

    Mail::send($mailable);

    // assert no exceptions thrown
    expect(true)->toBeTrue();
});

it('can create an attachment to a conversion', function () {
    $mailAttachment = $this->testModelWithConversion->getFirstMedia()->mailAttachment('thumb');

    expect($mailAttachment)->toBeInstanceOf(Attachment::class);
});

it('uses the file name and mime type of the conversion', function () {
    $media = $this->testModelWithConversion
        ->addMedia($this->getTestPng())
        ->toMediaCollection();

    $mailAttachment = $media->mailAttachment('thumb');

    expect($mailAttachment->as)->toBe('test-thumb.jpg');
    expect($mailAttachment->mime)->toBe('image/jpeg');
});

it('can send a mail with conversion attached', function () {
    $mailable = new MediaConversionAttachmentMail(Media::first());

    Mail::send($mailable);

    // assert no exceptions thrown
    expect(true)->toBeTrue();
});

it('attaches the correct file from its storage disk', function (string $conversionName, string $fileName, string $mimeType, ?string $conversionsDisk) {
    $diskName = $conversionsDisk ?: 'public';

    $media = $this->testModelWithConversion
        ->addMedia($this->getTestPng())
        ->storingConversionsOnDisk($diskName)
        ->toMediaCollection();

    $media->updateQuietly(['conversions_disk' => $conversionsDisk]);

    $mailable = $conversionName === ''
        ? new AttachmentMail($media)
        : new MediaConversionAttachmentMail($media);

    Mail::mailer('array')->send($mailable);

    $attachments = Mail::mailer('array')
        ->getSymfonyTransport()
        ->messages()
        ->first()
        ->getOriginalMessage()
        ->getAttachments();

    expect($attachments)->toHaveCount(1);
    expect($attachments[0]->getBody())->toBe(Storage::disk($conversionName === '' ? 'public' : $diskName)->get($media->getPathRelativeToRoot($conversionName)));
    expect($attachments[0]->getFilename())->toBe($fileName);
    expect($attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype())->toBe($mimeType);
})->with([
    'original' => ['', 'test.png', 'image/png'],
    'conversion' => ['thumb', 'test-thumb.jpg', 'image/jpeg'],
])
    ->with(['secondMediaDisk', 'public', null, '']);

it('will throw an exception when attaching a media specifying a non-existing conversion', function () {
    $mailable = new InvalidMediaConversionAttachmentMail(Media::first());

    Mail::send($mailable);
})->throws(InvalidConversion::class);
