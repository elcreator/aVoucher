<?php

namespace Elcreator\aVoucher\Codes;

use Carbon\Carbon;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The generated master key, kept in `avoucher_keys` encrypted with the aFina secret (which may
 * rotate: Crypt still opens it with a previous key). Created once on first use.
 */
final class KeyStore
{
    public const MASTER = 'master';

    public function __construct(private Crypt $crypt)
    {
    }

    public function master(): string
    {
        $stored = $this->read();

        if ($stored === null) {
            // A rolled-back key would leave codes hashed under a key no other process can read.
            if (DB::connection()->transactionLevel() > 0) {
                throw new \RuntimeException('The aVoucher key must be created outside a database transaction; resolve it before opening one.');
            }

            // Two first requests may race: the primary key keeps the first, both read it back.
            DB::table('avoucher_keys')->insertOrIgnore([
                'name' => self::MASTER,
                'value' => $this->crypt->encrypt(random_bytes(32), self::context()),
                'created_at' => Carbon::now(),
            ]);
            $stored = $this->read() ?? throw new \RuntimeException('The aVoucher key could not be stored.');
        }

        return $this->crypt->decrypt($stored, self::context());
    }

    private function read(): ?string
    {
        $value = DB::table('avoucher_keys')->where('name', self::MASTER)->value('value');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function context(): string
    {
        return 'avoucher/key/' . self::MASTER;
    }
}
