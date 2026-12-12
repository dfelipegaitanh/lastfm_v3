<?php

declare(strict_types=1);

namespace App\Enums\LastFm;

enum ChartPeriod: string
{
    case Monthly = 'monthly';
    case Weekly = 'weekly';
    case Yearly = 'yearly';
}
