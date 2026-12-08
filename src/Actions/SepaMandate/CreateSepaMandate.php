<?php

namespace FluxErp\Actions\SepaMandate;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\SepaMandate;
use FluxErp\Rulesets\SepaMandate\CreateSepaMandateRuleset;
use Illuminate\Validation\ValidationException;

class CreateSepaMandate extends FluxAction
{
    public static function models(): array
    {
        return [SepaMandate::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateSepaMandateRuleset::class;
    }

    public function performAction(): SepaMandate
    {
        $sepaMandate = app(SepaMandate::class, ['attributes' => $this->data]);
        $sepaMandate->save();

        return $sepaMandate->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $tenantContactExists = resolve_static(Contact::class, 'query')
            ->whereKey($this->getData('contact_id'))
            ->whereHasTenant($this->getData('tenant_id'))
            ->exists();

        $errors = [];
        if (! $tenantContactExists) {
            $errors['contact_id'] = ['Tenant has no such contact'];
        }

        if ($bankConnectionId = $this->getData('contact_bank_connection_id')) {
            $contactBankConnectionExists = resolve_static(ContactBankConnection::class, 'query')
                ->whereKey($bankConnectionId)
                ->where('contact_id', $this->getData('contact_id'))
                ->exists();

            if (! $contactBankConnectionExists) {
                $errors['bank_connection_id'] = ['Contact has no such bank connection'];
            }
        }

        if ($mandateReferenceNumber = $this->getData('mandate_reference_number')) {
            $mandateReferenceNumberExists = resolve_static(SepaMandate::class, 'query')
                ->withTrashed()
                ->where('tenant_id', $this->getData('tenant_id'))
                ->where('mandate_reference_number', $mandateReferenceNumber)
                ->exists();

            if ($mandateReferenceNumberExists) {
                $errors['mandate_reference_number'] = ['The mandate reference number has already been taken'];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag('createSepaMandate');
        }
    }
}
