<?php

namespace Elcreator\aVoucher\Redemption;

/** Internal: a conditional update lost a race; the transaction rolls back. */
final class BalanceConflict extends \RuntimeException
{
}
