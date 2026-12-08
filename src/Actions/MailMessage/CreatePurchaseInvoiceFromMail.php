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
use Spatie\Activitylog\Support\CauserResolver;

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

        return app(CauserResolver::class)->withCauser(
            null,
            function () use ($message): ?Collection {
                $subscriber = app(CreateMailExecutedSubscriber::class)->findAddress($message);

                return $subscriber->createPurchaseInvoice($message)
                    ?? $subscriber->createPurchaseInvoiceFromBody($message);
            }
        )
            ?? throw ValidationException::withMessages([
                'id' => ['Neither an attachment nor the text of the mail could be stored as a purchase invoice.'],
            ])
                ->errorBag('createPurchaseInvoiceFromMail');
    }

    protected function validateData(): void
    {
        parent::validateData();

        $message = resolve_static(Communication::class, 'query')
            ->whereKey($this->getData('id'))
            ->first(['id', 'html_body', 'text_body']);

        $errors = [];

        if (! $message->getMedia('attachments')->count()
            && blank(strip_tags($message->html_body ?? ''))
            && blank($message->text_body)
        ) {
            $errors['id'][] = 'The mail has neither an attachment nor a text.';
        } elseif (resolve_static(PurchaseInvoice::class, 'query')
            ->whereHas(
                'communications',
                fn (Builder $query) => $query->whereKey($message->getKey())
            )
            ->exists()
        ) {
            $errors['id'][] = 'The mail already has a purchase invoice.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)
                ->errorBag('createPurchaseInvoiceFromMail');
        }
    }
}
