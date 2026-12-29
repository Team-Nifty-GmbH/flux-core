<?php

namespace FluxErp\Mail;

use Closure;
use FluxErp\Actions\MailFolder\UpdateMailFolder;
use FluxErp\Contracts\DeletesMailMessages;
use FluxErp\Contracts\FlagsMailMessages;
use FluxErp\Contracts\MailSyncDriver;
use FluxErp\Contracts\ManagesMailFolders;
use FluxErp\Contracts\MarksMailMessagesAnswered;
use FluxErp\Contracts\MovesMailMessages;
use FluxErp\Contracts\ReportsSyncProgress;
use FluxErp\Models\Communication;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Webklex\PHPIMAP\Connection\Protocols\ProtocolInterface;
use Webklex\PHPIMAP\EncodingAliases;
use Webklex\PHPIMAP\IMAP;

class ImapMailSyncDriver implements DeletesMailMessages, FlagsMailMessages, MailSyncDriver, ManagesMailFolders, MarksMailMessagesAnswered, MovesMailMessages, ReportsSyncProgress
{
    protected ?Closure $progressCallback = null;

    public function moveMessage(Communication $message, MailFolder $target): ?string
    {
        $response = $this->openMessageFolder($message)
            ->moveMessage($target->slug, (int) $message->message_uid, null, IMAP::ST_UID)
            ->validatedData();

        if (! preg_match(
            '/\[COPYUID \d+ \d+ (\d+)]/i',
            implode("\n", Arr::flatten(Arr::wrap($response))),
            $matches
        )) {
            throw new RuntimeException('The mail server did not confirm moving mail ' . $message->getKey() . '.');
        }

        resolve_static(MailFolder::class, 'query')
            ->whereKey($message->mail_folder_id)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('last_skipped_uid')
                ->orWhere('last_skipped_uid', '<', (int) $message->message_uid)
            )
            ->update(['last_skipped_uid' => (int) $message->message_uid]);

        return $matches[1];
    }

    public function syncFolders(MailAccount $account): array
    {
        return $account->syncFolders();
    }

    public function syncMessages(MailFolder $folder): void
    {
        $builder = $folder->messages()->onProgress($this->progressCallback);

        $status = $builder->status();
        $uidValidity = data_get($status, 'uidvalidity');
        $uidsAreStale = ! is_null($uidValidity)
            && ! is_null($folder->uid_validity)
            && $folder->uid_validity !== (int) $uidValidity;

        $startUid = $this->resolveStartUid($folder, $status, $uidsAreStale);

        if ($uidsAreStale) {
            resolve_static(Communication::class, 'query')
                ->where('mail_account_id', $folder->mailAccount->getKey())
                ->where('mail_folder_id', $folder->getKey())
                ->update(['message_uid' => null]);

            resolve_static(MailFolder::class, 'query')
                ->whereKey($folder->getKey())
                ->update(['last_skipped_uid' => null]);
        }

        if (! is_null($startUid)) {
            $builder->newSince($startUid);
        }

        $builder->fetchAndStore();

        $builder->syncReadStatus();

        $builder->syncFlaggedStatus();

        if (! is_null($uidValidity) && $folder->uid_validity !== (int) $uidValidity) {
            UpdateMailFolder::make([
                'id' => $folder->getKey(),
                'uid_validity' => (int) $uidValidity,
            ])
                ->validate()
                ->execute();
        }
    }

    public function setMessageFlags(Communication $message, array $flags): void
    {
        $connection = $this->openMessageFolder($message);

        foreach (['is_seen' => '\\Seen', 'is_flagged' => '\\Flagged'] as $key => $flag) {
            if (array_key_exists($key, $flags)) {
                $this->storeFlag($connection, $message, $flag, (bool) $flags[$key]);
            }
        }
    }

    public function markMessageAnswered(Communication $message): void
    {
        $this->storeFlag($this->openMessageFolder($message), $message, '\\Answered', true);
    }

    public function deleteMessage(Communication $message): void
    {
        $connection = $this->openMessageFolder($message);

        if (! in_array('UIDPLUS', array_map(strtoupper(...), Arr::flatten(Arr::wrap(
            $connection->getCapabilities()->validatedData()
        ))), true)) {
            throw new RuntimeException(
                'The mail server of mail account ' . $message->mail_account_id . ' does not support UIDPLUS.'
            );
        }

        $this->storeFlag($connection, $message, '\\Deleted', true);
        $connection->requestAndResponse('UID EXPUNGE', [(string) (int) $message->message_uid])->validatedData();
    }

    public function createFolder(MailAccount $account, string $name, ?MailFolder $parent = null): array
    {
        $connection = $this->connection($account);
        $slug = $this->folderPath($parent?->slug, $name, $this->delimiter($connection));

        $connection->createFolder($slug)->validatedData();
        $this->subscribe($connection, $slug, true);

        return ['slug' => $slug];
    }

    public function renameFolder(MailFolder $folder, string $name): array
    {
        if (strcasecmp($folder->slug, 'INBOX') === 0) {
            throw new InvalidArgumentException('The inbox cannot be renamed.');
        }

        $connection = $this->connection($folder->mailAccount);
        $delimiter = $this->delimiter($connection);
        $slug = $this->folderPath(
            ! is_null($delimiter) && str_contains($folder->slug, $delimiter)
                ? Str::beforeLast($folder->slug, $delimiter)
                : null,
            $name,
            $delimiter
        );

        $oldSlugs = collect([$folder->getKey() => $folder->slug])
            ->union(
                is_null($delimiter)
                    ? []
                    : resolve_static(MailFolder::class, 'query')
                        ->whereKey($folder->descendantKeys())
                        ->pluck('slug', 'id')
                        ->filter(fn (string $childSlug): bool => str_starts_with($childSlug, $folder->slug . $delimiter))
            );
        $slugs = $oldSlugs->map(fn (string $oldSlug): string => $slug . Str::after($oldSlug, $folder->slug));

        if ($slugs->contains(fn (string $newSlug): bool => strlen($newSlug) > 255)) {
            throw new InvalidArgumentException('The new folder paths would be longer than 255 characters.');
        }

        $connection->renameFolder($folder->slug, $slug)->validatedData();

        foreach ($oldSlugs as $id => $oldSlug) {
            $this->subscribe($connection, $oldSlug, false);
            $this->subscribe($connection, $slugs->get($id), true);
        }

        return $slugs->all();
    }

    public function deleteFolder(MailFolder $folder): void
    {
        $connection = $this->connection($folder->mailAccount);
        $delimiter = $this->delimiter($connection);

        if ((int) data_get($connection->folderStatus($folder->slug, ['MESSAGES'])->validatedData(), 'messages') > 0
            || (! is_null($delimiter) && $connection->folders('', $folder->slug . $delimiter . '%')->validatedData())
        ) {
            throw new RuntimeException(
                'Mail folder ' . $folder->getKey() . ' still holds mails or subfolders on the mail server.'
            );
        }

        $connection->deleteFolder($folder->slug)->validatedData();
        $this->subscribe($connection, $folder->slug, false);
    }

    public function testConnection(MailAccount $account): bool
    {
        return ! is_null($account->connect());
    }

    public function withProgressCallback(?Closure $callback): static
    {
        $this->progressCallback = $callback;

        return $this;
    }

    protected function connection(MailAccount $account): ProtocolInterface
    {
        return ($account->getImapClient()
            ?? throw new RuntimeException('Mail account ' . $account->getKey() . ' is not connected.')
        )
            ->getConnection();
    }

    protected function delimiter(ProtocolInterface $connection): ?string
    {
        $delimiter = data_get(Arr::first(Arr::wrap($connection->folders('', '')->validatedData())), 'delimiter');

        return blank($delimiter) || strcasecmp($delimiter, 'NIL') === 0 ? null : $delimiter;
    }

    protected function folderPath(?string $parentPath, string $name, ?string $delimiter): string
    {
        if (! is_null($parentPath) && is_null($delimiter)) {
            throw new InvalidArgumentException('This mail server has no folder hierarchy.');
        }

        if (! is_null($delimiter) && str_contains($name, $delimiter)) {
            throw new InvalidArgumentException(
                'A folder name on this mail server must not contain "' . $delimiter . '".'
            );
        }

        $path = (is_null($parentPath) ? '' : $parentPath . $delimiter)
            . EncodingAliases::convert($name, 'utf-8', 'UTF7-IMAP');

        if (strlen($path) > 255) {
            throw new InvalidArgumentException('The folder path would be longer than 255 characters.');
        }

        return $path;
    }

    protected function openMessageFolder(Communication $message): ProtocolInterface
    {
        $client = $message->mailAccount->getImapClient()
            ?? throw new RuntimeException('Mail account ' . $message->mail_account_id . ' is not connected.');

        $source = $message->mailFolder;
        $status = $client->openFolder($source->slug, true);

        // After a UIDVALIDITY change the stored uid may name another mail.
        if ($source->uid_validity && (int) data_get($status, 'uidvalidity') !== $source->uid_validity) {
            throw new RuntimeException('The uids of mail folder ' . $source->getKey() . ' changed, sync it first.');
        }

        return $client->getConnection();
    }

    protected function storeFlag(ProtocolInterface $connection, Communication $message, string $flag, bool $set): void
    {
        $connection->store([$flag], (int) $message->message_uid, null, $set ? '+' : '-', true, IMAP::ST_UID)
            ->validatedData();
    }

    protected function subscribe(ProtocolInterface $connection, string $path, bool $subscribe): void
    {
        try {
            ($subscribe ? $connection->subscribeFolder($path) : $connection->unsubscribeFolder($path))
                ->validatedData();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    protected function resolveStartUid(MailFolder $folder, array $status, bool $uidsAreStale): ?int
    {
        // message_uid is a string column to accommodate non-numeric provider ids
        // (Graph, Gmail history ids). For IMAP-family drivers the value is always
        // numeric, but a lexicographic MAX would return "9" for {"9","10"}.
        // Cast to unsigned so the comparison stays numeric.
        $maxUid = resolve_static(Communication::class, 'query')
            ->where('mail_account_id', $folder->mailAccount->getKey())
            ->where('mail_folder_id', $folder->getKey())
            ->selectRaw('MAX(CAST(message_uid AS UNSIGNED)) AS max_uid')
            ->value('max_uid');

        $maxUid = max((int) $maxUid, (int) $folder->last_skipped_uid);

        if ($maxUid && ! $uidsAreStale) {
            return $maxUid;
        }

        $imapFolder = $folder->mailAccount->getImapFolder($folder->slug);

        if (! $imapFolder) {
            return null;
        }

        $since = $uidsAreStale
            ? resolve_static(Communication::class, 'query')
                ->where('mail_account_id', $folder->mailAccount->getKey())
                ->where('mail_folder_id', $folder->getKey())
                ->max('date')
            : null;

        $firstMessage = $imapFolder->messages()
            ->all()
            ->since($since ?? $folder->mailAccount->created_at)
            ->limit(1)
            ->get()
            ?->first();

        if ($firstMessage) {
            return max($firstMessage->getUid() - 1, 0);
        }

        return ! is_null($uidnext = data_get($status, 'uidnext'))
            ? max($uidnext - 1, 0)
            : null;
    }
}
