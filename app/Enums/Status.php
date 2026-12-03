<?php

namespace App\Enums;

enum Status: string
{
    case DRAFT = 'DRAFT';
    case NEEDS_REVIEW = 'NEEDS_REVIEW';
    case REVIEWED = 'REVIEWED';
    case PUBLISHED = 'PUBLISHED';
}
