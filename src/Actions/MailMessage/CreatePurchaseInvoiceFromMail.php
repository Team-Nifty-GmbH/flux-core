<?php

namespace FluxErp\Actions\MailMessage;

use FluxErp\Actions\FluxAction;
use FluxErp\Listeners\MailMessage\CreateMailExecutedSubscriber;
use FluxErp\Models\Communication;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Rulesets\MailMessage\CreatePurchaseInvoiceFromMailRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class CreatePurchaseInvoiceFromMail extends FluxAction
{
    public static function models(): array
    {
        return [PurchaseInvoice::class];
    }

    protected function getRulesets(): string|array
    {
        return CreatePurchaseInvoiceFromMailRuleset::class;
    }

    public function performAction(): Collection
    {
        $message = resolve_static(Communication::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        return app(CreateMailExecutedSubscriber::class)
            ->findAddress($message)
            ->createPurchaseInvoice($message)
            ?? new Collection();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $message = resolve_static(Communication::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        $errors = [];

        if (! $message->getMedia('attachments')->count()) {
            $errors['id'][] = __('The mail has no attachment.');
        } elseif (resolve_static(PurchaseInvoice::class, 'query')
            ->whereHas(
                'communications',
                fn (Builder $query) => $query->whereKey($message->getKey())
            )
            ->exists()
        ) {
            $errors['id'][] = __('The mail already has a purchase invoice.');
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag('createPurchaseInvoiceFromMail');
        }
    }
}
