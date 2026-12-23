<?php

namespace FluxErp\Actions\Document;

use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Enums\DocumentReviewStateEnum;
use FluxErp\Models\DocumentType;
use FluxErp\Models\Media;
use FluxErp\Rulesets\Document\UploadDocumentRuleset;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;

class UploadDocument extends FluxAction
{
    public static function models(): array
    {
        return [Media::class];
    }

    protected function getRulesets(): string|array
    {
        return UploadDocumentRuleset::class;
    }

    public function performAction(): Media
    {
        $model = morph_to($this->getData('model_type'), $this->getData('model_id'));

        $media = UploadMedia::make(Arr::whereNotNull([
            'model_type' => $this->getData('model_type'),
            'model_id' => $this->getData('model_id'),
            'media' => $this->getData('media'),
            'name' => $this->getData('name'),
            'collection_name' => 'documents',
            'disk' => $model->getRegisteredMediaCollections()
                ->firstWhere('name', 'documents')
                ?->diskName ?: 'local',
        ]))
            ->validate()
            ->execute();

        $media->forceFill([
            'document_type_id' => $this->getData('document_type_id'),
            'previous_version_id' => $this->getData('previous_version_id'),
            'checksum' => $media->calculateChecksum(),
            'document_date' => $this->getData('document_date'),
            'review_state' => DocumentReviewStateEnum::Pending,
        ])->save();

        if (resolve_static(ReviewDocument::class, 'canPerformAction', [false])) {
            return ReviewDocument::make([
                'id' => $media->getKey(),
                'review_state' => DocumentReviewStateEnum::Approved,
            ])
                ->validate()
                ->execute();
        }

        return $media->refresh();
    }

    protected function isValidPreviousVersion(): bool
    {
        return resolve_static(Media::class, 'query')
            ->documents()
            ->whereKey($this->getData('previous_version_id'))
            ->where('model_type', $this->getData('model_type'))
            ->where('model_id', $this->getData('model_id'))
            ->where('document_type_id', $this->getData('document_type_id'))
            ->where('review_state', DocumentReviewStateEnum::Approved)
            ->whereDoesntHave('nextVersion')
            ->exists();
    }

    protected function prepareForValidation(): void
    {
        $this->data['document_date'] ??= today()->toDateString();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $model = morph_to($this->getData('model_type'), $this->getData('model_id'));

        if (! static::canPerformAction(false) && ! $model->isDocumentOwnedBy(auth()->user())) {
            throw UnauthorizedException::forPermissions(['action.' . static::name()]);
        }

        $documentType = resolve_static(DocumentType::class, 'query')
            ->whereKey($this->getData('document_type_id'))
            ->first();

        if (! $documentType->isAllowedFor($this->getData('model_type'))
            || (
                ! $documentType->is_owner_uploadable
                && ! resolve_static(ReviewDocument::class, 'canPerformAction', [false])
            )
        ) {
            throw ValidationException::withMessages([
                'document_type_id' => [__('This document type cannot be uploaded here.')],
            ]);
        }

        if (! is_null($this->getData('previous_version_id')) && ! $this->isValidPreviousVersion()) {
            throw ValidationException::withMessages([
                'previous_version_id' => [
                    __('The previous version must be a current document of the same type on this record.'),
                ],
            ]);
        }
    }
}
