<?php

namespace FluxErp\Models;

use FluxErp\Contracts\IsSubscribable;
use FluxErp\Contracts\MentionsContent;
use FluxErp\Support\Html\RichTextSanitizer;
use FluxErp\Support\MediaLibrary\MediaAccess;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasParentChildRelations;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\RecordsMentions;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Arr;
use Spatie\MediaLibrary\HasMedia;

class Comment extends FluxModel implements HasMedia, IsSubscribable, MentionsContent
{
    use HasPackageFactory, HasParentChildRelations, HasUserModification, HasUuid, InteractsWithMedia, LogsActivity,
        RecordsMentions, SoftDeletes;

    protected $appends = [
        'user',
    ];

    protected $hidden = [
        'model_type',
    ];

    protected static function booted(): void
    {
        static::saving(function (Comment $comment): void {
            if ($comment->isDirty('comment')) {
                $comment->comment = resolve_static(
                    RichTextSanitizer::class,
                    'sanitize',
                    ['html' => $comment->comment]
                );
            }
        });

        static::updating(function (Comment $comment): void {
            if ($comment->isDirty('comment')) {
                $comment->edited_at = now();
            }
        });
    }

    // Public static methods
    public static function getGenericChannelEvents(): array
    {
        return [];
    }

    public static function getModelChannelEvents(): array
    {
        return [];
    }

    public static function restoring($callback): void
    {
        static::registerModelEvent('restoring', $callback);
    }

    protected function casts(): array
    {
        return [
            'is_internal' => 'boolean',
            'is_sticky' => 'boolean',
            'edited_at' => 'datetime',
        ];
    }

    // Relations
    public function model(): MorphTo
    {
        return $this->morphTo('model');
    }

    // Public methods
    public function allowsMediaAccess(): bool
    {
        return resolve_static(
            MediaAccess::class,
            'allowsRecord',
            ['modelType' => $this->model_type, 'modelId' => $this->model_id]
        );
    }

    public function broadcastOn(string $event): array
    {
        return array_merge(
            Arr::wrap(parent::broadcastOn($event)),
            $event === 'created' && $this->model_type === morph_alias(Ticket::class)
                ? [new PrivateChannel(resolve_static(Ticket::class, 'getBroadcastChannel'))]
                : []
        );
    }

    public function broadcastChannel(): string
    {
        return $this->model_type . '.' . $this->model_id;
    }

    /**
     * @return array<int, string>
     */
    public function mentionableColumns(): array
    {
        return ['comment'];
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }

    // Attributes
    protected function user(): Attribute
    {
        $user = $this->getCreatedBy();

        $userData = null;
        if ($user) {
            $userData = $user->only('id', 'name', 'email', 'user_code');
            $userData['avatar_url'] = method_exists($user, 'getAvatarUrl')
                ? $user->getAvatarUrl()
                : null;
        }

        return Attribute::get(fn () => $userData);
    }
}
