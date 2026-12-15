<?php

namespace App\Enums;

enum PRFRequisitionItemKind: int
{
    case NORMAL = 1;
    case TRANSACTION_CHARGE = 2;
}
