<?php

namespace Spatie\MediaLibrary\MediaCollections\Exceptions;

use Symfony\Component\HttpFoundation\File\UploadedFile;

class FileIsNotValid extends FileCannotBeAdded
{
    public static function create(UploadedFile $file): self
    {
        return new static("The file `{$file->getClientOriginalName()}` is not a valid upload. It did not originate from an HTTP file upload.");
    }
}
