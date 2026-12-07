<?php

declare(strict_types=1);

namespace App\Domain;

enum DeliveryMethod: string
{
    case Standard = 'standard';
    case Express = 'express';
}
