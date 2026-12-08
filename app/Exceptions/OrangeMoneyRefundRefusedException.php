<?php

namespace App\Exceptions;

use Exception;

/**
 * A refund refused before any money was sent. The message is shown to the back-office agent.
 */
class OrangeMoneyRefundRefusedException extends Exception {}
