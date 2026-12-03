<?php

namespace App\Enums;

enum ContentType: string
{
    case BUYING_GUIDE = 'BUYING_GUIDE';
    case BEST_GUIDE = 'BEST_GUIDE';
    case REVIEW = 'REVIEW';
    case COMPARISON = 'COMPARISON';
    case ALTERNATIVES = 'ALTERNATIVES';
    case HOW_TO = 'HOW_TO';
    case ADVICE = 'ADVICE';
    case DOG_BREED = 'DOG_BREED';
    case CAT_BREED = 'CAT_BREED';
    case HEALTH = 'HEALTH';
    case BLOG = 'BLOG';
    case PAGE = 'PAGE';
}
