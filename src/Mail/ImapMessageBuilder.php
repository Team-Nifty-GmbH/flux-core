<?php

namespace FluxErp\Mail;

use Closure;
use ErrorException;
use FluxErp\Actions\Communication\UpdateCommunication;
use FluxErp\Actions\MailFolder\UpdateMailFolder;
use FluxErp\Actions\MailMessage\CreateMailMessage;
use FluxErp\Actions\Tag\CreateTag;
use FluxErp\Models\Communication;
use FluxErp\Models\MailFolder;
use FluxErp\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\GetMessagesFailedException;
use Webklex\PHPIMAP\Exceptions\ResponseException;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Message;

class ImapMessageBuilder
{
    protected const int PARSE_MEMORY_FACTOR = 10;

    protected bool $filterUnseen = false;

    protected bool $filterSeen = false;

    protected bool $fetchBody = true;

    protected ?int $sinceUid = null;

    protected ?Closure $progressCallback = null;

    protected int $progressProcessed = 0;

    protected int $pageSize = 100;

    /** @var Collection<int, ImapMessage> */
    protected Collection $messages;

    public function __construct(protected readonly MailFolder $folder)
    {
        $this->messages = new Collection();
    }

    /**
     * Whether the server took the connection away, as opposed to any other
     * failure. Everything else is left alone rather than retried blindly.
     */
    public static function isLostConnection(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionFailedException
            || $exception instanceof GetMessagesFailedException
        ) {
            return true;
        }

        if (! $exception instanceof ErrorException && ! $exception instanceof RuntimeException) {
            return false;
        }

        // A stream failure only counts when it happened inside the imap client.
        // The same words turn up in unrelated failures, and retrying one of
        // those would repeat work that never touched the connection.
        if (! str_contains($exception->getFile(), 'webklex/php-imap')) {
            return false;
        }

        // php-imap reports the loss as a failed stream write, and PHP itself as
        // a broken pipe or a reset by the peer.
        return (bool) preg_match(
            '/broken pipe|connection closed|connection reset|fwrite|fread/i',
            $exception->getMessage()
        );
    }

    public function count(): int
    {
        return $this->messages->count();
    }

    public function fetch(): static
    {
        $imapFolder = $this->resolveImapFolder();

        if (! $imapFolder) {
            return $this;
        }

        $this->messages = new Collection();

        if (! is_null($this->sinceUid)) {
            $this->fetchNewMessages($imapFolder);
        }

        if ($this->filterUnseen || $this->filterSeen || is_null($this->sinceUid)) {
            $this->fetchFilteredMessages($imapFolder);
        }

        return $this;
    }

    public function fetchAndStore(): static
    {
        $this->overConnection(function (): void {
            $imapFolder = $this->resolveImapFolder();

            if (! $imapFolder) {
                return;
            }

            $onMessage = function (ImapMessage $imapMessage): void {
                $this->storeMessage($imapMessage);
            };

            if (! is_null($this->sinceUid)) {
                $this->fetchNewMessages($imapFolder, $onMessage);
            }

            if ($this->filterUnseen || $this->filterSeen || is_null($this->sinceUid)) {
                $this->fetchFilteredMessages($imapFolder, $onMessage);
            }
        });

        return $this;
    }

    /** @return Collection<int, ImapMessage> */
    public function get(): Collection
    {
        return $this->messages;
    }

    public function newSince(?int $uid): static
    {
        $this->sinceUid = $uid;

        return $this;
    }

    public function onProgress(?Closure $callback): static
    {
        $this->progressCallback = $callback;

        return $this;
    }

    public function reset(): static
    {
        $this->filterSeen = false;
        $this->filterUnseen = false;
        $this->fetchBody = true;
        $this->sinceUid = null;
        $this->progressProcessed = 0;
        $this->messages = new Collection();

        return $this;
    }

    public function seen(): static
    {
        $this->filterSeen = true;
        $this->filterUnseen = false;

        return $this;
    }

    public function status(): array
    {
        return $this->overConnection(fn (): array => $this->resolveImapFolder()?->examine() ?? []);
    }

    public function store(): static
    {
        $total = $this->messages->count();

        foreach ($this->messages as $imapMessage) {
            $this->storeMessage($imapMessage);
            $this->progressCallback?->__invoke(++$this->progressProcessed, $total);
        }

        return $this;
    }

    public function syncFlaggedStatus(): static
    {
        $flaggedUids = $this->overConnection(fn (): ?array => $this->resolveFlaggedUids());

        if (! is_null($flaggedUids)) {
            $this->reconcileFlag('is_flagged', $flaggedUids, true);
        }

        return $this;
    }

    public function syncReadStatus(): static
    {
        $unreadUids = $this->overConnection(fn (): ?array => $this->resolveUnseenUids());

        if (! is_null($unreadUids)) {
            $this->reconcileFlag('is_seen', $unreadUids, false);
        }

        return $this;
    }

    public function unseen(): static
    {
        $this->filterUnseen = true;
        $this->filterSeen = false;

        return $this;
    }

    public function withBody(): static
    {
        $this->fetchBody = true;

        return $this;
    }

    public function withoutBody(): static
    {
        $this->fetchBody = false;

        return $this;
    }

    protected function createMessage(ImapMessage $imapMessage): void
    {
        $tagIds = $this->resolveTagIds($imapMessage->flags);

        CreateMailMessage::make([
            'mail_account_id' => $this->folder->mailAccount->getKey(),
            'mail_folder_id' => $this->folder->getKey(),
            'message_id' => $imapMessage->messageId,
            'message_uid' => (string) $imapMessage->uid,
            'from' => $imapMessage->from,
            'to' => $imapMessage->to,
            'cc' => $imapMessage->cc,
            'bcc' => $imapMessage->bcc,
            'communication_type_enum' => 'mail',
            'date' => $imapMessage->date->toDateTimeString(),
            'subject' => $imapMessage->subject,
            'authentication_results' => $imapMessage->authenticationResults,
            'text_body' => $imapMessage->textBody,
            'html_body' => $imapMessage->htmlBody,
            'is_seen' => $imapMessage->isSeen,
            'is_flagged' => $imapMessage->isFlagged,
            'tags' => $tagIds,
            'attachments' => $imapMessage->attachments,
        ])
            ->validate()
            ->execute();
    }

    protected function fetchFilteredMessages(Folder $imapFolder, ?Closure $onMessage = null): void
    {
        try {
            $query = $imapFolder->messages()
                ->setFetchBody(false)
                ->leaveUnread()
                ->since($this->folder->mailAccount->created_at);

            if ($this->filterUnseen) {
                $query->unseen();
            } elseif ($this->filterSeen) {
                $query->seen();
            }
        } catch (ResponseException) {
            return;
        }

        $page = 0;
        do {
            $page++;
            $messages = $query->paginate(100, $page);

            foreach ($messages as $message) {
                $imapMessage = $this->makeMessage($message);

                if (! $imapMessage) {
                    continue;
                }

                if ($onMessage) {
                    $onMessage($imapMessage);
                    $this->progressCallback?->__invoke(++$this->progressProcessed, $messages->total());
                } else {
                    $this->messages->push($imapMessage);
                }
            }
        } while ($page !== $messages->lastPage());
    }

    protected function fetchNewMessages(Folder $imapFolder, ?Closure $onMessage = null): void
    {
        $lastUid = $this->sinceUid;
        $total = null;

        do {
            try {
                $messages = $imapFolder->messages()
                    ->setFetchBody(false)
                    ->leaveUnread()
                    ->limit($this->pageSize)
                    ->getByUidGreater($lastUid);
            } catch (ResponseException) {
                return;
            }

            $count = $messages->count();
            $total ??= $messages->total() ?: $count;

            while ($message = $messages->shift()) {
                $lastUid = max($lastUid, $message->getUid());
                $imapMessage = $this->makeMessage($message);

                if (! $imapMessage) {
                    continue;
                }

                if ($onMessage) {
                    $onMessage($imapMessage);
                    $this->progressCallback?->__invoke(++$this->progressProcessed, $total);
                } else {
                    $this->messages->push($imapMessage);
                }
            }
        } while ($count === $this->pageSize);
    }

    protected function freeMemory(): ?int
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));

        return $limit < 0 ? null : max($limit - memory_get_usage(true), 0);
    }

    protected function makeMessage(Message $message): ?ImapMessage
    {
        try {
            $maxSize = (int) config('flux.mail.max_message_size');

            if ($this->fetchBody && $maxSize > 0 && $message->getSize() > $maxSize) {
                Log::warning($this->skipMessage(
                    $message->getUid(),
                    $message->getSize() . ' bytes exceed the limit of ' . $maxSize
                ));
                $this->markSkipped($message->getUid());

                return null;
            }

            $freeMemory = $this->freeMemory();

            if ($this->fetchBody
                && ! is_null($freeMemory)
                && $message->getSize() * static::PARSE_MEMORY_FACTOR > $freeMemory
            ) {
                $this->skip(
                    $message->getUid(),
                    $message->getSize() . ' bytes need about ' . $message->getSize() * static::PARSE_MEMORY_FACTOR
                        . ' bytes of memory to parse, only ' . $freeMemory . ' bytes are free'
                );

                return null;
            }

            return ImapMessage::fromImapMessage($message, $this->fetchBody);
        } catch (Throwable $exception) {
            if (static::isLostConnection($exception)) {
                throw $exception;
            }

            report($exception);

            return null;
        } finally {
            if (function_exists('imap_errors')) {
                imap_errors();
            }
        }
    }

    /**
     * Run one piece of work against the mail server and repeat it once on a
     * fresh connection when the old one dies underneath it.
     *
     * The server closes an idle or long running connection on its own, and the
     * next write into that stream raises a PHP warning that Laravel turns into
     * an ErrorException, which ends the whole sync run. Repeating is safe
     * because storeMessage() looks a message up by its message id and updates
     * the existing row rather than writing a second one.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $operation
     * @return TReturn
     */
    protected function markSkipped(int $uid): void
    {
        UpdateMailFolder::make([
            'id' => $this->folder->getKey(),
            'last_skipped_uid' => $uid,
        ])
            ->validate()
            ->execute();
    }

    protected function overConnection(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (Throwable $exception) {
            if (! static::isLostConnection($exception)) {
                throw $exception;
            }
        }

        // The account caches its client, so the retry only reaches a live stream
        // once that cache is cleared.
        try {
            $this->reconnect();
        } catch (Throwable) {
            // The server is not answering at all. Report the lost connection
            // rather than the failed dial, which says nothing about the cause.
            throw $exception;
        }

        $this->progressProcessed = 0;

        return $operation();
    }

    /**
     * Build a new connection for the retry. Its own seam so a test can drive the
     * retry without an IMAP server behind it.
     */
    protected function reconnect(): void
    {
        $this->folder->mailAccount->reconnectImapClient();
    }

    protected function resolveImapFolder(): ?Folder
    {
        return $this->folder->mailAccount->getImapFolder($this->folder->slug);
    }

    protected function resolveTagIds(array $flags): array
    {
        $tagIds = [];
        $type = morph_alias(Communication::class);
        $existingTags = resolve_static(Tag::class, 'query')
            ->whereIn('name', $flags)
            ->where('type', $type)
            ->pluck('id', 'name')
            ->toArray();

        foreach ($flags as $flag) {
            if ($existingTag = data_get($existingTags, $flag)) {
                $tagIds[] = $existingTag;
            } else {
                $tagIds[] = CreateTag::make(['name' => $flag, 'type' => $type])
                    ->validate()
                    ->execute()
                    ->getKey();
            }
        }

        return $tagIds;
    }

    /**
     * Return the UIDs of the currently unseen messages on the server, or null
     * when the state could not be determined.
     *
     * Uses a plain IMAP SEARCH (a single round-trip returning only UIDs) instead
     * of fetching full message objects, so the read-status reconciliation no
     * longer scales with the number of unseen mails times a per-message fetch.
     *
     * Returns null (not an empty array) when the folder cannot be resolved or
     * the search fails, so the caller can skip reconciliation instead of
     * treating the failure as "nothing is unseen".
     *
     * @return array<int, int>|null
     */
    /**
     * Give every stored mail of the folder the value of the column the server reports:
     * $valueOfUids for the given uids, the opposite for all others.
     *
     * @param  array<int, int>  $uids
     */
    protected function reconcileFlag(string $column, array $uids, bool $valueOfUids): void
    {
        foreach ([true, false] as $isListed) {
            $value = $isListed === $valueOfUids;

            resolve_static(Communication::class, 'query')
                ->where('mail_account_id', $this->folder->mailAccount->getKey())
                ->where('mail_folder_id', $this->folder->getKey())
                ->when(
                    $isListed,
                    fn (Builder $query) => $query->whereIntegerInRaw('message_uid', $uids),
                    fn (Builder $query) => $query->whereIntegerNotInRaw('message_uid', $uids),
                )
                ->where($column, ! $value)
                ->eachById(
                    fn (Communication $message) => UpdateCommunication::make([
                        'id' => $message->getKey(),
                        $column => $value,
                    ])
                        ->validate()
                        ->execute()
                );
        }
    }

    /**
     * @return array<int, int>|null
     */
    protected function resolveFlaggedUids(): ?array
    {
        return $this->searchUids('FLAGGED');
    }

    protected function resolveUnseenUids(): ?array
    {
        return $this->searchUids('UNSEEN');
    }

    /**
     * @return array<int, int>|null
     */
    protected function searchUids(string $criterion): ?array
    {
        $imapFolder = $this->resolveImapFolder();

        if (! $imapFolder) {
            return null;
        }

        try {
            return $imapFolder->messages()
                ->setFetchBody(false)
                ->leaveUnread()
                ->where($criterion)
                ->search()
                ->map(fn (mixed $uid): int => (int) $uid)
                ->values()
                ->toArray();
        } catch (ResponseException) {
            return null;
        }
    }

    protected function skip(int $uid, string $reason, ?Throwable $previous = null): void
    {
        report(new RuntimeException($this->skipMessage($uid, $reason), previous: $previous));

        $this->markSkipped($uid);
    }

    protected function skipMessage(int $uid, string $reason): string
    {
        return 'Skipped IMAP message ' . $uid . ' in mail folder ' . $this->folder->getKey() . ': ' . $reason;
    }

    protected function storeMessage(ImapMessage $imapMessage): void
    {
        try {
            $existing = resolve_static(Communication::class, 'query')
                ->where('mail_account_id', $this->folder->mailAccount->getKey())
                ->where('message_id', $imapMessage->messageId)
                ->first();

            if (! $existing) {
                try {
                    $this->createMessage($imapMessage);
                } catch (ValidationException $exception) {
                    $this->skip($imapMessage->uid, $exception->getMessage(), $exception);
                }
            } else {
                try {
                    UpdateCommunication::make([
                        'id' => $existing->getKey(),
                        'mail_folder_id' => $this->folder->getKey(),
                        'message_uid' => (string) $imapMessage->uid,
                        'communication_type_enum' => 'mail',
                        'is_seen' => $imapMessage->isSeen,
                        'is_flagged' => $imapMessage->isFlagged,
                    ])
                        ->validate()
                        ->execute();
                } catch (ValidationException $exception) {
                    report(new RuntimeException(
                        'Skipped updating IMAP message ' . $imapMessage->uid . ' in mail folder '
                            . $this->folder->getKey() . ': ' . $exception->getMessage(),
                        previous: $exception,
                    ));
                }
            }
        } finally {
            File::delete(array_column($imapMessage->attachments, 'media'));
        }
    }
}
