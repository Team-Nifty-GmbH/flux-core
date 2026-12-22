<?php

namespace FluxErp\Livewire\Support;

use FluxErp\Livewire\Forms\CommentForm;
use FluxErp\Models\Comment;
use FluxErp\Models\Scopes\FamilyTreeScope;
use FluxErp\Models\User;
use FluxErp\Settings\CoreSettings;
use FluxErp\Support\Html\RichTextSanitizer;
use FluxErp\Support\Mentions\MentionPillRefresher;
use FluxErp\Traits\Livewire\Actions;
use FluxErp\Traits\Livewire\BindsModelRecord;
use FluxErp\Traits\Livewire\WithFilePond;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Modelable;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Exceptions\UnauthorizedException;

abstract class Comments extends Component
{
    use Actions, BindsModelRecord, WithFilePond, WithPagination;

    #[Locked]
    public bool $canAnswerCustomer = false;

    public CommentForm $commentForm;

    public int $commentPage = 1;

    public int $commentsLastPage = 1;

    public int $commentsPerPage = 10;

    /**
     * Setting this to true means that the component is public used.
     * This means that the user has to decide if he wants non-users to see his comment.
     */
    #[Locked]
    public bool $isPublic = true;

    #[Modelable]
    public ?int $modelId = null;

    protected string $modelType;

    public function mount(): void
    {
        $this->canAnswerCustomer = $this->modelAnswersCustomer();

        if ($this->modelId < 1) {
            return;
        }

        if (! Auth::check()) {
            $this->isPublic = false;
        }
    }

    public function render(): View|Factory|Application
    {
        return view('flux::livewire.support.comments');
    }

    #[Renderless]
    public function delete(int $id): bool
    {
        $this->commentForm->reset();
        $this->commentForm->id = $id;

        try {
            $this->commentForm->delete();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->commentForm);

            return false;
        }

        return true;
    }

    #[Renderless]
    public function loadComments(): array
    {
        if (! $this->modelId) {
            return [];
        }

        /** @var Model $record */
        $record = resolve_static($this->modelType, 'query')
            ->whereKey($this->modelId)
            ->first();

        if (! $record) {
            return [];
        }

        try {
            $comments = resolve_static(Comment::class, 'withTemporaryGlobalScopes', [
                'scopes' => [
                    'media' => fn (Builder $query) => $query->with('media'),
                    'ordered' => fn (Builder $query) => $query->orderBy('id', 'desc'),
                    resolve_static(FamilyTreeScope::class, 'class') => app(FamilyTreeScope::class),
                ],
            ])
                ->where('model_type', morph_alias($this->modelType))
                ->where('model_id', $this->modelId)
                ->whereNull('parent_id')
                ->when(
                    ! Auth::user() instanceof User,
                    function ($query): void {
                        $query->where('is_internal', false);
                    }
                )
                ->paginate(page: $this->commentPage);

            $refresher = app(MentionPillRefresher::class);

            $data = $comments->getCollection()->map(function ($comment) use ($refresher): Comment {
                $comment->is_current_user = $this->isCurrentUser($comment);

                $this->refreshMentionPills($comment, $refresher);

                return $comment;
            });

            return $comments->setCollection($data)->toArray();
        } finally {
            resolve_static(
                Comment::class,
                'removeGlobalScopes',
                [
                    'scopes' => [
                        'media',
                        'ordered',
                        resolve_static(FamilyTreeScope::class, 'class'),
                    ],
                ]
            );
        }
    }

    #[Renderless]
    public function loadMoreComments(): array
    {
        $this->commentPage++;

        return $this->loadComments();
    }

    #[Renderless]
    public function loadStickyComments(): array
    {
        if (! $this->modelId) {
            return [];
        }

        $recordExists = resolve_static($this->modelType, 'query')
            ->whereKey($this->modelId)
            ->exists();

        if (! $recordExists) {
            return [];
        }

        $comments = resolve_static(Comment::class, 'withTemporaryGlobalScopes', [
            'scopes' => [
                'media' => fn (Builder $query) => $query->with('media:id,name,model_type,model_id,disk'),
                'ordered' => fn (Builder $query) => $query->orderBy('id', 'desc'),
            ],
        ])
            ->where('model_type', morph_alias($this->modelType))
            ->where('model_id', $this->modelId)
            ->when(
                ! Auth::user() instanceof User,
                fn (Builder $query) => $query->where('is_internal', false)
            )
            ->where('is_sticky', true)
            ->get();

        $refresher = app(MentionPillRefresher::class);

        return $comments
            ->map(function (Comment $comment) use ($refresher): Comment {
                $comment->is_current_user = $this->isCurrentUser($comment);

                $this->refreshMentionPills($comment, $refresher);

                return $comment;
            })
            ->toArray();
    }

    #[Renderless]
    public function saveComment(array $comment, array $files = []): ?array
    {
        $this->commentForm->reset();
        $this->commentForm->fill(array_merge(
            $comment,
            [
                'model_type' => morph_alias($this->modelType),
                'model_id' => $this->modelId,
                'is_internal' => auth()->user()?->getMorphClass() !== morph_alias(User::class)
                    ? false
                    : ! $this->modelAnswersCustomer() || data_get($comment, 'is_internal', true),
            ]
        )
        );

        if (! $this->commentForm->is_internal && ! auth()->user()) {
            $this->commentForm->setCheckPermission(false);
        }

        try {
            DB::transaction(function () use ($files): void {
                $this->commentForm->save();
                $this->submitFiles(
                    'default',
                    $files,
                    morph_alias(Comment::class),
                    $this->commentForm->id
                );
            });
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->commentForm);

            return null;
        }

        $result = $this->commentForm->getActionResult()->load('media:id,name,model_type,model_id,disk');
        $comment = $result->toArray();
        $comment['user']['avatar_url'] = Auth::user()?->getAvatarUrl();
        $comment['is_current_user'] = $this->isCurrentUser($result);

        return $comment;
    }

    #[Renderless]
    public function toggleSticky(int $id): void
    {
        $this->commentForm->reset();
        $this->commentForm->fill([
            'id' => $id,
            'is_sticky' => ! resolve_static(Comment::class, 'query')
                ->whereKey($id)
                ->value('is_sticky'),
        ]);

        try {
            $this->commentForm->save();
        } catch (ValidationException $e) {
            exception_to_notifications($e, $this, form: $this->commentForm);
        }
    }

    #[Renderless]
    public function updateComment(int $id, string $comment): ?array
    {
        $this->commentForm->reset();
        $this->commentForm->fill([
            'id' => $id,
            'comment' => $comment,
        ]);

        try {
            $this->commentForm->save();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->commentForm);

            return null;
        }

        $comment = $this->commentForm->getActionResult();
        $this->refreshMentionPills($comment, app(MentionPillRefresher::class));

        return [
            'id' => $comment->getKey(),
            'comment' => $comment->comment,
            'edited_at' => $comment->edited_at,
        ];
    }

    protected function isCurrentUser(Comment $comment): bool
    {
        return $comment->getRawOriginal('created_by')
            === auth()->user()?->getMorphClass() . ':' . auth()->id();
    }

    protected function modelAnswersCustomer(): bool
    {
        return in_array(
            morph_alias($this->modelType),
            app(CoreSettings::class)->customer_comment_models
        );
    }

    protected function refreshMentionPills(Comment $comment, MentionPillRefresher $refresher): void
    {
        if (is_string($comment->comment)) {
            // Rows written before comments were sanitized on save are still raw
            $comment->comment = $refresher->refresh(
                resolve_static(RichTextSanitizer::class, 'sanitize', ['html' => $comment->comment])
            );
        }

        if ($comment->relationLoaded('children')) {
            $comment->children->each(function (Comment $child) use ($refresher): void {
                $this->refreshMentionPills($child, $refresher);
            });
        }
    }
}
