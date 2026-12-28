<?php

namespace FluxErp\Actions\PrintJob;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\PrintJob;
use FluxErp\Rulesets\PrintJob\CreatePrintJobRuleset;
use FluxErp\Support\MediaLibrary\MediaAccess;
use Spatie\Permission\Exceptions\UnauthorizedException;

class CreatePrintJob extends FluxAction
{
    protected bool $force = false;

    public static function models(): array
    {
        return [PrintJob::class];
    }

    protected function getRulesets(): string|array
    {
        return CreatePrintJobRuleset::class;
    }

    // for files the system picked itself, never for ids from a request
    public function force(bool $force = true): static
    {
        $this->force = $force;

        return $this;
    }

    public function performAction(): PrintJob
    {
        $printJob = app(PrintJob::class, ['attributes' => $this->getData()]);
        $printJob->save();

        return $printJob->fresh();
    }

    public function prepareForValidation(): void
    {
        $this->data['user_id'] ??= auth()->id();
        $this->data['quantity'] ??= 1;
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (
            ! $this->force
            && ! resolve_static(MediaAccess::class, 'allowsKeys', ['keys' => [$this->getData('media_id')]])
        ) {
            throw UnauthorizedException::forPermissions(['action.' . static::name()]);
        }
    }
}
