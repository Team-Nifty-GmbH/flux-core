<?php

namespace FluxErp\Http\Controllers;

use FluxErp\Helpers\Helper;
use FluxErp\Helpers\ResponseHelper;
use FluxErp\Models\Comment;
use FluxErp\Support\Html\RichTextSanitizer;
use FluxErp\Traits\Model\Commentable;
use Illuminate\Http\JsonResponse;

class CommentController extends Controller
{
    public function show(string $modelType, string $id): JsonResponse
    {
        $model = Helper::classExists(classString: $modelType, isModel: $modelType);

        $traits = $model ? class_uses_recursive($model) : [];
        if (! $model || ! array_key_exists(Commentable::class, $traits)) {
            return ResponseHelper::createResponseFromBase(statusCode: 404, data: ['route' => 'route not found']);
        }

        $modelInstance = app($model);
        $modelInstance = $modelInstance::query()
            ->whereKey($id)
            ->first();

        if (! $modelInstance) {
            return ResponseHelper::createResponseFromBase(statusCode: 404, data: ['id' => 'model instance not found']);
        }

        return ResponseHelper::createResponseFromBase(
            statusCode: 200,
            data: $modelInstance->comments()
                ->orderBy('comments.id', 'DESC')
                ->paginate()
                // Rows written before comments were sanitized on save are still raw
                ->through(fn (Comment $comment): Comment => $this->sanitize($comment))
        );
    }

    protected function sanitize(Comment $comment): Comment
    {
        $comment->comment = resolve_static(
            RichTextSanitizer::class,
            'sanitize',
            ['html' => $comment->comment]
        );

        if ($comment->relationLoaded('children')) {
            $comment->children->each(fn (Comment $child): Comment => $this->sanitize($child));
        }

        return $comment;
    }
}
