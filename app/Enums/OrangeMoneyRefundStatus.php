<?php

namespace App\Enums;

enum OrangeMoneyRefundStatus: string
{
    /** Recorded, and the cash-in is being sent. */
    case Pending = 'pending';

    case Succeeded = 'succeeded';

    /** Orange clearly rejected the cash-in: no money left, a new attempt is allowed. */
    case Failed = 'failed';

    /** The outcome is unknown: never sent again automatically. */
    case ToCheck = 'to_check';
}
