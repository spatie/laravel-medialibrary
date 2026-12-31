---
title: Moving media
weight: 7
---

You can move a media item from one model (or collection/disk) to another with `move()`:

```php
$mediaItem = $model->getFirstMedia();

$movedMediaItem = $mediaItem->move($anotherModel, 'new-collection', 's3');
```

Under the hood, `move()` copies the file to `$anotherModel`, creates a **new** `Media` record (with a new `id` and `uuid`), transfers `name`, `custom_properties`, and `manipulations`, runs any conversions defined on `$anotherModel`, and force-deletes the original `Media` record.

When the file cannot be read from its disk, a `DiskCannotBeAccessed` exception is thrown and the original media is left untouched.

You can also pass a new filename as the fourth argument:

```php
$movedMediaItem = $mediaItem->move($anotherModel, 'new-collection', 's3', 'renamed.jpg');
```

## Copying media

To duplicate a media item onto another model while keeping the original intact, use `copy()`:

```php
$mediaItem = $model->getFirstMedia();

$copiedMediaItem = $mediaItem->copy($anotherModel, 'new-collection', 's3');
```

`copy()` also accepts an optional `$fileName` fourth argument and a fifth callback argument (`?Closure $fileAdderCallback`) if you want to tweak the underlying `FileAdder` before saving:

```php
$copiedMediaItem = $mediaItem->copy(
    $anotherModel,
    'new-collection',
    's3',
    'renamed.jpg',
    fn (FileAdder $fileAdder) => $fileAdder->withResponsiveImages(),
);
```

### Copying media together with its conversions

The `copy` method generates all conversions and responsive images of the copied media from scratch. When the model you copy to defines the same conversions as the original, you can use `copyWithConversions` to copy the files that were already generated instead.

```php
$copiedMediaItem = $mediaItem->copyWithConversions($anotherModel, 'new-collection');
```

On S3 compatible disks the files are copied on the server, with multiple requests running at the same time.

Conversions are matched by name. A conversion is generated as usual when it was not generated for the original yet, when `$anotherModel` defines it with another file format, or when its file cannot be copied. All conversions are generated again when the conversions of the copy are stored on a different disk than the conversions of the original.
