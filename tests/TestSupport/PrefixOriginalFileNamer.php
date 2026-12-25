<?php

namespace Spatie\MediaLibrary\Tests\TestSupport;

use Spatie\MediaLibrary\Support\FileNamer\DefaultFileNamer;

class PrefixOriginalFileNamer extends DefaultFileNamer
{
    public function originalFileName(string $fileName): string
    {
        return 'named-'.parent::originalFileName($fileName);
    }
}
