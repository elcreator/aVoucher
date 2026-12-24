<?php

namespace Elcreator\aVoucher\Manager;

use Elcreator\aFina\Admin\WriteGate;

/**
 * The manager page needs no condition beyond the permission: its routes run behind the `mgr` middleware
 * (manager session, CSRF token) and the module ACL. The agent tools keep eMCP's stricter gate.
 */
final class ManagerGate implements WriteGate
{
    public function check(bool $destructive): void
    {
    }
}
