import { createStoreExtension, defineFilePond } from 'filepond';
import { locale as localeDE } from 'filepond/locales/de-de.js';
import { locale as localeEN } from 'filepond/locales/en-gb.js';
import {
    appendEntryImageView,
    createFilePondEntryList,
} from 'filepond/templates';

// Bundled locales - no additional requests needed
const bundledLocales = {
    de: localeDE,
    en: localeEN,
};

function loadLocale(lang) {
    return bundledLocales[lang] || bundledLocales['en'];
}

defineFilePond({
    EntryListView: {
        template: appendEntryImageView(createFilePondEntryList(), {
            enableEdit: false,
            enableReset: false,
        }),
    },
});

const UploadStore = createStoreExtension({
    name: 'UploadStore',
    props: {
        upload: null,
        shouldStore: () => true,
    },
    factory: ({ props }) => ({
        storeEntry: (entry, { onprogress, signal }) =>
            props.upload(entry, onprogress, signal),
    }),
});

// Livewire's upload error callback carries no status, the resource timing does.
// An observer instead of getEntriesByType, the timing buffer fills up and then drops entries.
// Safari reports no responseStatus and falls back to the generic error label.
let lastLivewireUploadStatus = null;
new PerformanceObserver((list) => {
    list.getEntries()
        .filter((entry) => entry.name.includes('/upload-file'))
        .forEach((entry) => {
            lastLivewireUploadStatus = entry.responseStatus;
        });
}).observe({ type: 'resource' });

// Files larger than this use the chunked upload endpoint to bypass
// PHP's post_max_size / Octane FrankenPHP request body limits.
// 1 MB stays well under the 2 MB upload_max_filesize default once Livewire's
// base64 encoding inflates the payload by ~33%.
const CHUNK_THRESHOLD = 1024 * 1024;
const CHUNK_SIZE = 1024 * 1024;
const CHUNK_ATTEMPTS = 3;
const CHUNK_TIMEOUT = 120 * 1000;

function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.content : '';
}

function isAuthenticated() {
    const meta = document.querySelector('meta[name="user-authenticated"]');
    return meta?.content === 'true';
}

async function readJsonSafe(response) {
    try {
        return await response.json();
    } catch (e) {
        return null;
    }
}

async function chunkedUpload(file, progress, signal) {
    const initResponse = await fetch('/file-pond/chunk', {
        method: 'POST',
        signal,
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
            'Upload-Length': String(file.size),
            'Upload-Name': btoa(
                String.fromCharCode(...new TextEncoder().encode(file.name)),
            ),
        },
    });

    const initBody = await readJsonSafe(initResponse);

    if (!initResponse.ok) {
        throw Object.assign(
            new Error(initBody?.statusMessage || 'Chunked upload init failed'),
            { status: initResponse.status },
        );
    }

    const transferId = initBody?.data?.transfer_id;
    if (!transferId) {
        throw new Error('Chunked upload init returned no transfer id');
    }

    const patchUrl = '/file-pond/chunk?patch=' + encodeURIComponent(transferId);

    let offset = 0;
    let attempt = 1;
    while (offset < file.size) {
        const end = Math.min(offset + CHUNK_SIZE, file.size);
        const chunk = file.slice(offset, end);

        const patchResponse = await fetch(patchUrl, {
            method: 'PATCH',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'Content-Type': 'application/offset+octet-stream',
                'Upload-Offset': String(offset),
                'Upload-Length': String(file.size),
                'Upload-Name': btoa(
                    String.fromCharCode(...new TextEncoder().encode(file.name)),
                ),
            },
            body: chunk,
            signal: AbortSignal.any([
                signal,
                AbortSignal.timeout(CHUNK_TIMEOUT),
            ]),
        }).catch(() => null);

        signal.throwIfAborted();

        const status = patchResponse?.status ?? 0;
        const patchBody = patchResponse
            ? await readJsonSafe(patchResponse)
            : null;

        if (patchResponse?.ok) {
            offset = patchBody?.data?.offset ?? end;
            attempt = 1;
            progress?.(true, offset, file.size);
            continue;
        }

        if (status === 404 && attempt > 1) {
            break;
        }

        if (status === 409 && patchBody?.errors?.offset > offset) {
            offset = patchBody.errors.offset;
            attempt = 1;
            progress?.(true, offset, file.size);
            continue;
        }

        if ((status === 0 || status >= 500) && attempt < CHUNK_ATTEMPTS) {
            attempt++;
            await new Promise((resolve) => setTimeout(resolve, 1000 * attempt));
            continue;
        }

        throw Object.assign(
            new Error(
                patchBody?.statusMessage ||
                    `Chunk upload failed (${status || 'network'})`,
            ),
            { status },
        );
    }

    return transferId;
}

//  TODO: error on tree refresh - renderLevel undefined - and is called several times

export default function (
    $wire,
    $ref,
    lang,
    modalTranslations,
    inputTranslation,
    { chunked = true } = {},
) {
    let pond = null;
    const tempFileIds = new Map();
    const locale = {
        ...loadLocale(lang),
        storeError: '{{error.message}}',
    };

    return {
        tempFilesId: [],
        isLoadingFiles: [],
        selectedCollection: null,
        readOnly: false,
        fileCount: null,
        multipleFileUpload: true,
        chunkedEnabled: chunked && isAuthenticated(),
        async setCollection(collectionName, id = null) {
            if (collectionName !== null) {
                //  on selected - check if collection is single file upload
                this.multipleFileUpload = !(await $wire.hasSingleFile(
                    id,
                    collectionName,
                ));
                this.readOnly = await $wire.readOnly(id, collectionName);
                //  check if collection is read-only - disable file upload if true
            } else {
                // on deselect - reset to default on init
                this.multipleFileUpload = true;
                this.readOnly = false;
            }

            pond.multiple = this.multipleFileUpload;
            pond.disabled = this.readOnly;
            pond.locale = {
                ...locale,
                ...(inputTranslation.readyForUpload && {
                    storeStorageComplete: inputTranslation.readyForUpload,
                }),
                descriptionBrowseDrop: this.readOnly
                    ? inputTranslation.uploadDisabled
                    : locale.descriptionBrowseDrop,
            };
            this.selectedCollection = collectionName;
        },
        loadFilePond(fileCountGetter) {
            // return file-count for the selected folder
            this.fileCount = fileCountGetter.bind(this);

            pond = $ref.querySelector('file-pond');

            if (!pond) {
                return;
            }

            pond.noAttribution = true;
            pond.locale = locale;
            pond.extensions = [
                [
                    UploadStore,
                    {
                        upload: (entry, onprogress, signal) =>
                            this.upload(entry, onprogress, signal),
                    },
                ],
            ];
            pond.multiple = this.multipleFileUpload;

            pond.on('removeEntry', ({ entry }) => {
                this.isLoadingFiles = this.isLoadingFiles.filter(
                    (id) => id !== entry.id,
                );
                this.tempFilesId = this.tempFilesId.filter(
                    (id) => id !== tempFileIds.get(entry.id),
                );
                tempFileIds.delete(entry.id);
            });
        },
        async upload(entry, onprogress, signal) {
            const genericError = loadLocale(lang).storeError;

            if (!this.isLoadingFiles.includes(entry.id)) {
                this.isLoadingFiles.push(entry.id);
            }

            try {
                const tempFileId = await this.uploadFile(
                    entry.file,
                    onprogress,
                    signal,
                    genericError,
                );

                signal.throwIfAborted();

                tempFileIds.set(entry.id, tempFileId);
                this.tempFilesId.push(tempFileId);
                this.confirmReplace(entry);

                return tempFileId;
            } finally {
                this.isLoadingFiles = this.isLoadingFiles.filter(
                    (id) => id !== entry.id,
                );
            }
        },
        async uploadFile(file, onprogress, signal, genericError) {
            if (this.chunkedEnabled && file.size > CHUNK_THRESHOLD) {
                let signedPath;
                try {
                    signedPath = await chunkedUpload(
                        file,
                        (lengthComputable, loaded, total) =>
                            onprogress({ lengthComputable, loaded, total }),
                        signal,
                    );
                } catch (e) {
                    if (signal.aborted) {
                        throw e;
                    }

                    throw new Error(
                        (e?.status === 429 && inputTranslation.tooManyFiles) ||
                            e?.message ||
                            genericError,
                    );
                }

                const tempFileId = await $wire.acceptChunkedUpload(
                    signedPath,
                    this.selectedCollection,
                );

                if (!tempFileId) {
                    throw new Error(genericError);
                }

                return tempFileId;
            }

            return new Promise((resolve, reject) => {
                signal.addEventListener('abort', () => reject(signal.reason), {
                    once: true,
                });

                $wire.upload(
                    'files',
                    file,
                    async (tempFileId) => {
                        if (
                            await $wire.validateOnDemand(
                                tempFileId,
                                this.selectedCollection,
                            )
                        ) {
                            resolve(tempFileId);
                        } else {
                            // the validation message is already shown as a notification
                            reject(new Error(genericError));
                        }
                    },
                    () =>
                        reject(
                            new Error(
                                (lastLivewireUploadStatus === 429 &&
                                    inputTranslation.tooManyFiles) ||
                                    genericError,
                            ),
                        ),
                    (event) =>
                        onprogress({
                            lengthComputable: true,
                            loaded: event.detail.progress,
                            total: 100,
                        }),
                );
            });
        },
        confirmReplace(entry) {
            // if single file upload, show the confirm dialog - to replace file
            if (
                this.multipleFileUpload ||
                this.fileCount === null ||
                this.fileCount() === undefined ||
                this.fileCount() <= 0
            ) {
                return;
            }

            $tsui
                .interaction('dialog')
                .wireable($wire.id)
                .question(
                    modalTranslations.title,
                    modalTranslations.description,
                )
                .confirm(modalTranslations.labelAccept)
                .cancel(modalTranslations.labelReject, () => {
                    pond.removeEntries(entry.id);
                })
                .send();
        },
        clearFilesOnLeave() {
            if (pond !== null && this.tempFilesId.length > 0) {
                this.clearPond();
            }
        },
        async submitFiles(
            collectionName,
            successCallback,
            modelType = null,
            modelId = null,
        ) {
            const response = await $wire.submitFiles(
                collectionName,
                this.tempFilesId,
                modelType,
                modelId,
            );

            if (response && pond !== null) {
                this.clearPond();
                await successCallback.bind(this)(this.multipleFileUpload);
            }
        },
        clearPond() {
            this.tempFilesId = [];
            pond.removeEntries();
        },
    };
}
