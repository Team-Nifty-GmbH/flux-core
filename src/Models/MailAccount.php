<?php

namespace FluxErp\Models;

use FluxErp\Actions\MailFolder\CreateMailFolder;
use FluxErp\Actions\MailFolder\DeleteMailFolder;
use FluxErp\Actions\MailFolder\UpdateMailFolder;
use FluxErp\Events\MailAccount\Connecting;
use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\Pivots\MailAccountUser;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\LogsActivity;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;
use Webklex\IMAP\Facades\Client as ImapClient;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapBadRequestException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\ResponseException;
use Webklex\PHPIMAP\Exceptions\RuntimeException;
use Webklex\PHPIMAP\Folder;

class MailAccount extends FluxModel
{
    use HasPackageFactory, HasUserModification, HasUuid, LogsActivity;

    public const int MAX_FAILED_LOGINS = 5;

    public bool $supportsHierarchicalFolders = true;

    protected $hidden = [
        'password',
        'smtp_password',
    ];

    protected ?Collection $imapFolders = null;

    private ?Client $imapClient = null;

    protected static function booted(): void
    {
        static::updating(function (MailAccount $mailAccount): void {
            if ($mailAccount->isDirty([
                'protocol',
                'host',
                'port',
                'encryption',
                'email',
                'password',
                'has_o_auth',
                'has_valid_certificate',
            ])) {
                $mailAccount->failed_logins = 0;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'smtp_password' => 'encrypted',
            'has_auto_assign' => 'boolean',
            'has_o_auth' => 'boolean',
            'has_valid_certificate' => 'boolean',
            'smtp_has_valid_certificate' => 'boolean',
        ];
    }

    // Relations
    public function mailFolders(): HasMany
    {
        return $this->hasMany(MailFolder::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'mail_account_user')
            ->using(MailAccountUser::class)
            ->withPivot('is_default');
    }

    public function mailMessages(): HasMany
    {
        return $this->hasMany(Communication::class);
    }

    // Public methods
    public function appendToSentFolder(string $message): void
    {
        if (! $this->host || ! $this->email) {
            return;
        }

        $sentFolder = $this->mailFolders()
            ->where('is_sent', true)
            ->first();

        if (! $sentFolder) {
            return;
        }

        try {
            $this->getImapClient()
                ?->getConnection()
                ->appendMessage($sentFolder->slug, $message, ['\Seen'])
                ->validatedData();
        } catch (Throwable $e) {
            report($e);
        } finally {
            $this->disconnectImapClient();
        }
    }

    /**
     * @throws ImapBadRequestException
     * @throws RuntimeException
     * @throws ResponseException
     * @throws ConnectionFailedException
     * @throws AuthFailedException
     * @throws ImapServerErrorException
     */
    public function connect(): ?Client
    {
        if (! $this->usesImap() || $this->isSyncPaused()) {
            return null;
        }

        event(new Connecting($this));

        try {
            $client = ImapClient::make([
                'protocol' => $this->protocol ?: 'imap',
                'host' => $this->host,
                'port' => $this->port,
                'encryption' => $this->encryption,
                'validate_cert' => $this->has_valid_certificate,
                'username' => $this->username ?: $this->email,
                'password' => $this->password,
                'authentication' => $this->has_o_auth ? 'oauth' : null,
            ])
                ->connect();
        } catch (AuthFailedException $e) {
            $this->countFailedLogin();
            logger($e->getMessage(), ['mail_account_id' => $this->id]);

            return null;
        } catch (ImapServerErrorException $e) {
            if (! str_contains($e->getMessage(), '[UNAVAILABLE]')) {
                $this->countFailedLogin();
            }

            throw $e;
        }

        $this->clearFailedLogins();

        return $client;
    }

    public function disconnectImapClient(): void
    {
        $client = $this->imapClient;
        $this->imapClient = null;
        $this->imapFolders = null;

        try {
            $client?->disconnect();
        } catch (Throwable) {
        } finally {
            // The client logs out again when PHP destroys it. If the server closed the connection, disconnect() may
            // return without a logout and keep the stream, and the second attempt would throw outside of any catch.
            if ($client?->connection instanceof ImapProtocol) {
                $client->connection->reset();
            }
        }
    }

    public function getImapClient(): ?Client
    {
        if (is_null($this->imapClient)) {
            $this->imapClient = $this->connect();
        }

        return $this->imapClient;
    }

    public function getImapFolder(string $path): ?Folder
    {
        if (is_null($this->imapFolders)) {
            $client = $this->getImapClient();

            if (! $client) {
                return null;
            }

            $this->imapFolders = $client->getFolders(false)->keyBy('path');
        }

        return $this->imapFolders->get($path);
    }

    public function isSyncPaused(): bool
    {
        return $this->failed_logins >= static::MAX_FAILED_LOGINS;
    }

    public function mailer(): Mailer
    {
        $fromName = $this->smtp_from_name
            ?: auth()->user()?->name
            ?: config('mail.from.name');

        $config = [
            'transport' => $this->smtp_mailer,
            'username' => $this->smtp_user ?? $this->smtp_email,
            'password' => $this->smtp_password,
            'host' => $this->smtp_host,
            'port' => $this->smtp_port,
            'encryption' => $this->smtp_encryption,
            'timeout' => config('flux.mail.smtp_timeout') ?: 60,
            'from_address' => $this->smtp_email,
            'from_name' => $fromName,
        ];

        $mailer = Mail::build($config);

        if ($this->smtp_has_valid_certificate === false) {
            $transport = $mailer->getSymfonyTransport();
            $stream = $transport instanceof EsmtpTransport ? $transport->getStream() : null;

            if ($stream instanceof SocketStream) {
                $stream->setStreamOptions([
                    'ssl' => [
                        'verify_peer' => false,
                        'verify_peer_name' => false,
                        'allow_self_signed' => true,
                    ],
                ]);
            }
        }

        $mailer->alwaysFrom($this->smtp_email, $fromName);

        if ($this->smtp_reply_to) {
            $mailer->alwaysReplyTo($this->smtp_reply_to);
        }

        return $mailer;
    }

    /**
     * Drop the cached client and connect again.
     *
     * The client is held for the lifetime of the model, so once the server has
     * closed the connection every later call hands out the same dead stream.
     * Anything recovering from a lost connection has to clear the cache first,
     * otherwise it retries into the same broken socket.
     */
    public function reconnectImapClient(): ?Client
    {
        $this->disconnectImapClient();

        return $this->getImapClient();
    }

    public function syncFolders(): array
    {
        $client = $this->getImapClient();

        if (! $client) {
            return [];
        }

        $folderIds = [];
        $folders = $client->getFolders($this->supportsHierarchicalFolders, soft_fail: true);
        $sentPath = $this->specialUseSentPath($client);

        foreach ($folders as $folder) {
            $folderIds = array_merge($folderIds, $this->syncFolder($folder, sentPath: $sentPath));
        }

        $staleFolders = resolve_static(MailFolder::class, 'query')
            ->whereKeyNot(array_values($folderIds))
            ->where('mail_account_id', $this->getKey())
            ->get(['id', 'parent_id']);

        $staleFolderIds = array_flip($staleFolders->modelKeys());

        $staleFolders
            ->reject(fn (MailFolder $folder): bool => array_key_exists($folder->parent_id ?? 0, $staleFolderIds))
            ->each(
                fn (MailFolder $folder) => DeleteMailFolder::make(['id' => $folder->getKey()])
                    ->validate()
                    ->execute()
            );

        return $folderIds;
    }

    public function usesImap(): bool
    {
        return in_array(
            $this->protocol ?: 'imap',
            app(MailDriverManager::class)->imapFamilyDriverNames(),
            true
        );
    }

    // Protected methods
    protected function clearFailedLogins(): void
    {
        if (! $this->exists || ! $this->failed_logins) {
            return;
        }

        $this->forceFill(['failed_logins' => 0])
            ->syncOriginalAttribute('failed_logins');

        resolve_static(MailAccount::class, 'query')
            ->whereKey($this->getKey())
            ->update(['failed_logins' => 0]);
    }

    protected function countFailedLogin(): void
    {
        if (! $this->exists) {
            return;
        }

        $this->failed_logins++;
        $this->syncOriginalAttribute('failed_logins');

        resolve_static(MailAccount::class, 'query')
            ->whereKey($this->getKey())
            ->increment('failed_logins');
    }

    /**
     * The folder the server flags as \Sent (RFC 6154 SPECIAL-USE) is the sent folder, whatever its name.
     * Only a server that flags none falls back to the usual english and german names. Either way only
     * when the folder first appears, so a folder unmarked by hand stays unmarked.
     */
    protected function isNewSentFolder(Folder $folder, ?string $sentPath): bool
    {
        $isSent = is_null($sentPath)
            ? in_array($folder->name, $this->sentFolderNames())
            : $folder->path === $sentPath;

        return $isSent
            && ! $this->mailFolders()
                ->where('is_sent', true)
                ->exists();
    }

    /**
     * @return array<int, string>
     */
    protected function sentFolderNames(): array
    {
        return resolve_static(Language::class, 'query')
            ->pluck('language_code')
            ->push(app()->getLocale())
            ->unique()
            ->flatMap(fn (string $locale): array => explode(
                ',',
                trans('Sent,Sent Items,Sent Messages,Sent Mail', [], $locale)
            ))
            ->map(fn (string $name): string => trim($name))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Webklex keeps no SPECIAL-USE attribute on its folders, so the raw LIST answer is asked once per sync.
     * A server that does not answer it leaves the names to decide.
     */
    protected function specialUseSentPath(Client $client): ?string
    {
        $folders = rescue(
            fn (): array => Arr::wrap($client->getConnection()->folders('', '*')->validatedData()),
            [],
            false
        );

        foreach ($folders as $path => $folder) {
            if (in_array('\\Sent', (array) data_get($folder, 'flags'), true)) {
                return (string) $path;
            }
        }

        return null;
    }

    /**
     * @return array<string, bool>
     */
    protected function junkAndTrashFlags(Folder $folder): array
    {
        $names = [
            'is_junk' => ['Junk', 'Spam', 'Junk E-Mail', 'Junk Email'],
            'is_trash' => ['Trash', 'Deleted Items', 'Deleted Messages', 'Deleted'],
        ];

        return collect($names)
            ->filter(fn (array $folderNames, string $flag): bool => in_array($folder->name, $folderNames)
                && ! $this->mailFolders()->where($flag, true)->exists()
            )
            ->map(fn (): bool => true)
            ->all();
    }

    protected function syncFolder(Folder $folder, ?int $parentId = null, ?string $sentPath = null): array
    {
        $folderIds = [];
        $mailFolder = resolve_static(MailFolder::class, 'query')
            ->where('mail_account_id', $this->getKey())
            ->where('slug', $folder->path)
            ->first();

        $action = $mailFolder?->getKey()
            ? UpdateMailFolder::class
            : CreateMailFolder::class;

        $mailFolder = $action::make([
            'id' => $mailFolder?->getKey(),
            'mail_account_id' => $this->getKey(),
            'parent_id' => $parentId,
            'name' => $folder->name,
            'slug' => $folder->path,
            // A \Noselect folder is a container only (e.g. Exchange "Public Folders"),
            // selecting it fails. Keep it for the tree, but never sync its messages.
            ...($folder->no_select ? ['is_active' => false] : []),
            ...(! $mailFolder && $this->isNewSentFolder($folder, $sentPath) ? ['is_sent' => true] : []),
            ...$this->junkAndTrashFlags($folder),
        ])
            ->validate()
            ->execute();

        $folderIds[$folder->path] = $mailFolder->getKey();

        if ($folder->hasChildren()) {
            foreach ($folder->getChildren() as $child) {
                $folderIds = array_merge($folderIds, $this->syncFolder($child, $mailFolder->getKey(), $sentPath));
            }
        }

        return $folderIds;
    }
}
