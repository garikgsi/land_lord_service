<?php

declare(strict_types=1);

namespace App\Entity;

enum FilePurpose: string
{
    case Attachment = 'attachment';
    case Egrn = 'egrn';
    case Avatar = 'avatar';
}
