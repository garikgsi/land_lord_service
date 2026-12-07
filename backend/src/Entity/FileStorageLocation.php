<?php

declare(strict_types=1);

namespace App\Entity;

enum FileStorageLocation: string
{
    case Fileable = 'fileable';
    case Contract = 'contract';
    case Egrn = 'egrn';
    case Avatar = 'avatar';
}
