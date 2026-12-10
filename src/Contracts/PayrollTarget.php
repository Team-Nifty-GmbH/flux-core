<?php

namespace FluxErp\Contracts;

use FluxErp\Models\PayrollRun;

interface PayrollTarget
{
    public static function label(): string;

    /**
     * @return array<string, string> file name => file contents
     */
    public function export(PayrollRun $run): array;
}
