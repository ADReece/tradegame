<?php

namespace App\Enums;

enum UseAction: int
{
    case None = 0;
    case Wear = 1;
    case Consume = 2;
    case Open = 3;
}
