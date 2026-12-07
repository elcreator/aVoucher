<?php

namespace Elcreator\aVoucher\Codes;

/** A code just created. The clear code lives only in this object; it is never written anywhere in clear. */
final readonly class IssuedCode
{
    public function __construct(
        public int $id,
        public string $uuid,
        #[\SensitiveParameter] public string $code,
        public string $last4,
    ) {
    }
}
