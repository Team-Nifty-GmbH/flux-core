<?php

namespace FluxErp\Actions\LedgerAccount;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Rulesets\LedgerAccount\DeleteLedgerAccountRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class DeleteLedgerAccount extends FluxAction
{
    public static function models(): array
    {
        return [LedgerAccount::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteLedgerAccountRuleset::class;
    }

    public function performAction(): mixed
    {
        return resolve_static(LedgerAccount::class, 'query')
            ->whereKey($this->data['id'])
            ->first()
            ->delete();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(FixedAsset::class, 'query')
            ->withoutGlobalScope(UserTenantScope::class)
            ->where(fn (Builder $query): Builder => $query
                ->where('depreciation_ledger_account_id', $this->getData('id'))
                ->orWhere('disposal_ledger_account_id', $this->getData('id'))
                ->orWhere('ledger_account_id', $this->getData('id'))
            )
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'id' => ['The ledger account is used by fixed assets and cannot be deleted.'],
            ])
                ->errorBag('deleteLedgerAccount');
        }
    }
}
