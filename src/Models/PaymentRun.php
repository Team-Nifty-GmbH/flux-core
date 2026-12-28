<?php

namespace FluxErp\Models;

use FluxErp\Casts\Money;
use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Enums\SepaMandateTypeEnum;
use FluxErp\Models\Pivots\OrderPaymentRun;
use FluxErp\States\PaymentRun\PaymentRunState;
use FluxErp\States\PaymentRun\Pending;
use FluxErp\States\PaymentRun\Successful;
use FluxErp\Traits\Model\HasFrontendAttributes;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\LogsActivity;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Support\LogOptions;

class PaymentRun extends FluxModel
{
    use HasFrontendAttributes, HasUserModification, HasUuid, LogsActivity {
        LogsActivity::getActivitylogOptions as baseGetActivitylogOptions;
    }

    // § 67 AWV: single payments above this amount must be reported
    public const AWV_THRESHOLD = '50000';

    protected $hidden = [
        'export_file',
    ];

    public static function exceedsAwvThreshold(string|int|float|null $amount): bool
    {
        return bccomp(bcabs((string) ($amount ?? 0)), static::AWV_THRESHOLD, 2) === 1;
    }

    protected function casts(): array
    {
        return [
            'state' => PaymentRunState::class,
            'payment_run_type_enum' => PaymentRunTypeEnum::class,
            'sepa_mandate_type_enum' => SepaMandateTypeEnum::class,
            'instructed_execution_date' => 'date',
            'exported_at' => 'datetime',
            'is_instant_payment' => 'boolean',
            'is_single_booking' => 'boolean',
            'total_amount' => Money::class,
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        $options = $this->baseGetActivitylogOptions();

        // The exported file is large and already kept on the run itself
        return $options->logExcept(array_merge($options->logExceptAttributes, ['export_file']));
    }

    // Relations
    public function bankConnection(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class);
    }

    public function isSentToBank(): bool
    {
        return $this->state instanceof Pending || $this->state instanceof Successful;
    }

    public function recalculateTotalAmount(): static
    {
        static::query()
            ->whereKey($this->getKey())
            ->update([
                'total_amount' => DB::raw(
                    '(select coalesce(sum(`amount`), 0) from `order_payment_run` '
                    . 'where `order_payment_run`.`payment_run_id` = `payment_runs`.`id`)'
                ),
            ]);

        return $this;
    }

    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class, 'order_payment_run')
            ->using(OrderPaymentRun::class);
    }
}
