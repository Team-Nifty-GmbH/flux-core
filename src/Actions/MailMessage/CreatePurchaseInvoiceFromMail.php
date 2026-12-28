<?php

namespace FluxErp\Actions\MailMessage;

use FluxErp\Actions\FluxAction;
use FluxErp\Listeners\MailMessage\CreateMailExecutedSubscriber;
use FluxErp\Models\Communication;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Rulesets\MailMessage\CreatePurchaseInvoiceFromMailRuleset;
use FluxErp\Support\MediaLibrary\MediaAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Support\CauserResolver;
use Spatie\Permission\Exceptions\UnauthorizedException;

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

        $subscriber = app(CreateMailExecutedSubscriber::class);

        return app(CauserResolver::class)->withCauser(
            null,
            fn () => $subscriber
                ->findAddress($message)
                ->createPurchaseInvoice($message)
        )
            ?? throw ValidationException::withMessages([
                'id' => [
                    'No attachment of the mail could be stored as a purchase invoice.',
                    ...$subscriber->getPurchaseInvoiceErrors(),
                ],
            ])
                ->errorBag('createPurchaseInvoiceFromMail');
    }

    protected function validateData(): void
    {
        parent::validateData();

        $message = resolve_static(Communication::class, 'query')
            ->whereKey($this->getData('id'))
            ->first(['id']);

        if (
            resolve_static(MediaAccess::class, 'appliesToUser')
            && ! resolve_static(
                MediaAccess::class,
                'allowsRecord',
                ['modelType' => $message->getMorphClass(), 'modelId' => $message->getKey()]
            )
        ) {
            throw UnauthorizedException::forPermissions(['action.' . static::name()]);
        }

        $errors = [];

        if (! $message->getMedia('attachments')->count()) {
            $errors['id'][] = 'The mail has no attachment.';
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
