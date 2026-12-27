/**
 * Nuxbe Mobile Bridge
 * Provides native mobile functionality when running in Capacitor
 */

const parseWebUrl = (address, base) => {
    try {
        const url = new URL(address, base);

        return ['http:', 'https:'].includes(url.protocol) ? url : null;
    } catch {
        return null;
    }
};

// The open server and the ones set up in the app
const knownServers = async (Preferences) => {
    const servers = [window.location.origin];

    try {
        servers.push((await Preferences.get({ key: 'server_url' })).value);

        const { value } = await Preferences.get({ key: 'server_history' });
        servers.push(...JSON.parse(value || '[]').map((server) => server.url));
    } catch {
        // Go on with the servers read so far
    }

    return servers;
};

/**
 * Origin of the known server a notification comes from, null for any other.
 * Matched by host if there is no port, older servers leave it out.
 */
const findServer = async (address, Preferences) => {
    const url = parseWebUrl(address);

    if (!url || url.origin === window.location.origin) {
        return url?.origin ?? null;
    }

    const servers = (await knownServers(Preferences))
        .map((server) => parseWebUrl(server))
        .filter(Boolean);
    const match =
        servers.find((server) => server.origin === url.origin) ??
        servers.find((server) => !url.port && server.hostname === url.hostname);

    return match?.origin ?? null;
};

// A path of the server itself. /login-mobile opens the path, so it cannot be one.
const isPagePath = (path, server) => {
    if (typeof path !== 'string' || !path.startsWith('/')) {
        return false;
    }

    const url = parseWebUrl(path, server);

    try {
        return (
            url?.origin === server &&
            !url.pathname.startsWith('//') &&
            !decodeURIComponent(url.pathname).includes('login-mobile')
        );
    } catch {
        return false;
    }
};

const initializeNativeBridge = async () => {
    // Only initialize if Capacitor is available
    if (!window.Capacitor) {
        return null;
    }

    const bridge = {};

    try {
        const Capacitor = window.Capacitor;
        const Plugins = Capacitor.Plugins || {};
        const App = Plugins.App;
        const Browser = Plugins.Browser;
        const Camera = Plugins.Camera;
        const CapacitorBarcodeScanner = Plugins.CapacitorBarcodeScanner;
        const Preferences = Plugins.Preferences;
        const PushNotifications = Plugins.PushNotifications;

        // Handle push notification tap - Deep Link Navigation
        if (PushNotifications) {
            PushNotifications.addListener(
                'pushNotificationActionPerformed',
                async (notification) => {
                    const { url, path } = notification.notification?.data ?? {};
                    const server = await findServer(url, Preferences);

                    if (!server || !isPagePath(path, server)) {
                        return;
                    }

                    if (server === window.location.origin && window.Livewire) {
                        window.Livewire.navigate(path);
                    } else {
                        window.location.href =
                            server +
                            '/login-mobile?redirect=' +
                            encodeURIComponent(path);
                    }
                },
            );
        }

        // Check if running in native app
        bridge.isNative = () => Capacitor.isNativePlatform();

        // Get platform
        bridge.getPlatform = () => Capacitor.getPlatform();

        // Change server
        bridge.changeServer = async () => {
            try {
                if (Preferences) {
                    await Preferences.remove({ key: 'server_url' });
                }
                // Use correct URL scheme per platform
                const baseUrl =
                    Capacitor.getPlatform() === 'android'
                        ? 'http://localhost'
                        : 'capacitor://localhost';
                window.location.href = baseUrl + '/index.html';
                return { success: true };
            } catch (error) {
                return {
                    success: false,
                    error: error.message,
                };
            }
        };

        // Passkey bridge: WebAuthn cannot run in WKWebView for a multi-tenant
        // app (no Associated Domains entitlement is possible per-tenant), so
        // delegate to the system browser via a PKCE-protected redirect flow.
        if (App && Browser) {
            const PASSKEY_REDIRECT_URI = 'nuxbe://auth-callback';
            const PASSKEY_TIMEOUT_MS = 5 * 60 * 1000;

            const base64UrlEncode = (bytes) => {
                let str = '';
                bytes.forEach((b) => {
                    str += String.fromCharCode(b);
                });

                return btoa(str)
                    .replace(/\+/g, '-')
                    .replace(/\//g, '_')
                    .replace(/=+$/, '');
            };

            const generatePkcePair = async () => {
                const verifierBytes = new Uint8Array(32);
                crypto.getRandomValues(verifierBytes);
                const verifier = base64UrlEncode(verifierBytes);
                const digest = await crypto.subtle.digest(
                    'SHA-256',
                    new TextEncoder().encode(verifier),
                );
                const challenge = base64UrlEncode(new Uint8Array(digest));

                return { verifier, challenge };
            };

            const waitForCallback = () =>
                new Promise((resolve, reject) => {
                    let handle = null;
                    let timer = null;
                    const cleanup = () => {
                        if (handle) handle.remove();
                        if (timer) clearTimeout(timer);
                    };

                    Promise.resolve(
                        App.addListener('appUrlOpen', (event) => {
                            if (
                                !event?.url ||
                                !event.url.startsWith(PASSKEY_REDIRECT_URI)
                            ) {
                                return;
                            }

                            cleanup();
                            try {
                                const u = new URL(event.url);
                                const error = u.searchParams.get('error');
                                if (error) {
                                    reject(new Error(error));
                                    return;
                                }

                                const code = u.searchParams.get('code');
                                if (!code) {
                                    reject(new Error('missing_code'));
                                    return;
                                }

                                resolve(code);
                            } catch (e) {
                                reject(e);
                            }
                        }),
                    ).then((h) => {
                        handle = h;
                    });

                    timer = setTimeout(() => {
                        cleanup();
                        reject(new Error('passkey_bridge_timeout'));
                    }, PASSKEY_TIMEOUT_MS);
                });

            const csrf = () =>
                document.querySelector('meta[name=csrf-token]')?.content || '';

            const exchange = async (code, verifier) => {
                const r = await fetch('/auth/passkey-bridge/exchange', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                    },
                    body: JSON.stringify({
                        code,
                        code_verifier: verifier,
                    }),
                });

                const body = await r.json().catch(() => ({}));

                if (!r.ok) {
                    throw new Error(body.statusMessage || 'exchange_failed');
                }

                return body.data || {};
            };

            bridge.passkeyLogin = async () => {
                try {
                    const { verifier, challenge } = await generatePkcePair();
                    const url = new URL(
                        '/auth/passkey-bridge/login',
                        window.location.origin,
                    );
                    url.searchParams.set('code_challenge', challenge);
                    url.searchParams.set('redirect_uri', PASSKEY_REDIRECT_URI);

                    const callbackPromise = waitForCallback();
                    await Browser.open({
                        url: url.toString(),
                        presentationStyle: 'popover',
                    });

                    const code = await callbackPromise;
                    await Browser.close().catch(() => {});

                    const { magic_login_url: magicLoginUrl } = await exchange(
                        code,
                        verifier,
                    );

                    if (magicLoginUrl) {
                        window.location.href = magicLoginUrl;
                    }

                    return { success: true };
                } catch (error) {
                    await Browser.close().catch(() => {});

                    return {
                        success: false,
                        error: error?.message || 'passkey_login_failed',
                    };
                }
            };

            bridge.passkeyRegister = async () => {
                try {
                    const { verifier, challenge } = await generatePkcePair();
                    const startResp = await fetch(
                        '/auth/passkey-bridge/start-registration',
                        {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                Accept: 'application/json',
                                'X-CSRF-TOKEN': csrf(),
                            },
                            body: JSON.stringify({
                                code_challenge: challenge,
                                redirect_uri: PASSKEY_REDIRECT_URI,
                            }),
                        },
                    );

                    const startBody = await startResp.json().catch(() => ({}));

                    if (!startResp.ok) {
                        throw new Error(
                            startBody.statusMessage || 'start_failed',
                        );
                    }

                    const bridgeUrl = startBody.data?.bridge_url;

                    const callbackPromise = waitForCallback();
                    await Browser.open({
                        url: bridgeUrl,
                        presentationStyle: 'popover',
                    });

                    const code = await callbackPromise;
                    await Browser.close().catch(() => {});
                    await exchange(code, verifier);

                    return { success: true };
                } catch (error) {
                    await Browser.close().catch(() => {});

                    return {
                        success: false,
                        error: error?.message || 'passkey_register_failed',
                    };
                }
            };

            // Override the global helper used by the existing
            // <x-authenticate-passkey> button on the login page so it goes
            // through the bridge when running inside the Capacitor app.
            window.authenticateWithPasskey = async () => bridge.passkeyLogin();
        }

        // Camera - Capture new photo
        if (Camera) {
            bridge.capturePhoto = async () => {
                try {
                    const image = await Camera.getPhoto({
                        quality: 90,
                        allowEditing: false,
                        resultType: 'base64',
                        source: 'camera',
                    });

                    return {
                        success: true,
                        base64: image.base64String,
                        format: image.format,
                    };
                } catch (error) {
                    return {
                        success: false,
                        error: error.message,
                    };
                }
            };

            // Pick photo from gallery
            bridge.pickPhoto = async () => {
                try {
                    const image = await Camera.getPhoto({
                        quality: 90,
                        allowEditing: false,
                        resultType: 'base64',
                        source: 'photos',
                    });

                    return {
                        success: true,
                        base64: image.base64String,
                        format: image.format,
                    };
                } catch (error) {
                    return {
                        success: false,
                        error: error.message,
                    };
                }
            };
        }

        // Barcode Scanner
        if (CapacitorBarcodeScanner) {
            bridge.scanBarcode = async () => {
                try {
                    const result = await CapacitorBarcodeScanner.scanBarcode({
                        hint: 'ALL',
                        scanButton: false,
                    });

                    if (result.ScanResult) {
                        return {
                            success: true,
                            barcode: result.ScanResult,
                            format: result.format || 'unknown',
                        };
                    }

                    return {
                        success: false,
                        error: 'No barcode detected',
                    };
                } catch (error) {
                    return {
                        success: false,
                        error: error.message,
                    };
                }
            };
        }

        // Status Bar - Update based on dark mode
        const StatusBar = Plugins.StatusBar;
        if (StatusBar) {
            // Ensure StatusBar does NOT overlay WebView (content below status bar)
            StatusBar.setOverlaysWebView({ overlay: false });

            bridge.setDarkMode = async (isDark) => {
                try {
                    if (isDark) {
                        await StatusBar.setStyle({ style: 'DARK' });
                        await StatusBar.setBackgroundColor({
                            color: '#1e293b',
                        });
                    } else {
                        await StatusBar.setStyle({ style: 'LIGHT' });
                        await StatusBar.setBackgroundColor({
                            color: '#ffffff',
                        });
                    }
                    return { success: true };
                } catch (error) {
                    return { success: false, error: error.message };
                }
            };

            bridge.updateStatusBarFromDOM = async () => {
                const isDark =
                    document.documentElement.classList.contains('dark') ||
                    document.body.classList.contains('dark');
                return bridge.setDarkMode(isDark);
            };
        }

        // Watch for dark mode changes automatically
        const observeDarkMode = () => {
            if (!bridge.updateStatusBarFromDOM) return;

            const observer = new MutationObserver((mutations) => {
                for (const mutation of mutations) {
                    if (mutation.attributeName === 'class') {
                        bridge.updateStatusBarFromDOM();
                    }
                }
            });

            observer.observe(document.documentElement, {
                attributes: true,
                attributeFilter: ['class'],
            });
            observer.observe(document.body, {
                attributes: true,
                attributeFilter: ['class'],
            });

            // Initial update
            bridge.updateStatusBarFromDOM();
        };

        // Start observing when DOM is ready
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', observeDarkMode);
        } else {
            observeDarkMode();
        }
    } catch (error) {
        // Silent fail
    }

    return bridge;
};

// Share target: plugins are resolved live on each call so the page can be
// opened before the native bridge has injected window.Capacitor.
const shareTargetPlugins = () => {
    const plugins = window.Capacitor?.Plugins;

    return plugins?.Preferences && plugins?.Filesystem ? plugins : null;
};

export const loadSharedFiles = async () => {
    const plugins = shareTargetPlugins();

    if (!plugins) {
        return null;
    }

    const { value } = await plugins.Preferences.get({
        key: 'pending_shared_files',
    });
    const metas = value ? JSON.parse(value) : [];
    const files = [];

    for (const meta of metas) {
        // Chosen for another server in the native share sheet
        if (
            meta.server &&
            new URL(meta.server).origin !== window.location.origin
        ) {
            continue;
        }

        try {
            const { data } = await plugins.Filesystem.readFile({
                path: meta.path,
                directory: 'CACHE',
            });
            const bytes = Uint8Array.from(atob(data), (char) =>
                char.charCodeAt(0),
            );

            files.push(
                new File([bytes], meta.name, {
                    type: meta.mimeType || 'application/octet-stream',
                }),
            );
        } catch (error) {
            console.error(
                '[SHARE TARGET] Failed to read shared file:',
                meta.path,
                error,
            );
        }
    }

    return files;
};

export const clearSharedFiles = async () => {
    const plugins = shareTargetPlugins();

    if (!plugins) {
        return;
    }

    try {
        await plugins.Preferences.remove({ key: 'pending_shared_files' });
        await plugins.Filesystem.rmdir({
            path: 'shared_files',
            directory: 'CACHE',
            recursive: true,
        });
    } catch (error) {
        console.error('[SHARE TARGET] Cleanup failed:', error);
    }
};

const SHARE_TARGET_TOKEN_KEY = 'share-target-token-issued';

let runningShareTargetSync = null;

/**
 * The native share sheet uploads without opening the app. It gets a token of its
 * own that only works for the share target, one per app start, and loses it as
 * soon as nobody is signed in.
 */
export const syncShareTargetToken = () => {
    // Page load and livewire:navigated overlap. A second token would revoke the
    // first one while it is still on its way to the plugin.
    runningShareTargetSync ??= issueShareTargetToken().finally(() => {
        runningShareTargetSync = null;
    });

    return runningShareTargetSync;
};

const issueShareTargetToken = async () => {
    const plugins = window.Capacitor?.Plugins;

    if (!plugins?.NuxbeShare) {
        return;
    }

    const meta = (name) =>
        document.head.querySelector(`meta[name="${name}"]`)?.content;

    try {
        if (meta('user-authenticated') !== 'true') {
            sessionStorage.removeItem(SHARE_TARGET_TOKEN_KEY);
            await plugins.NuxbeShare.clearCredentials();

            return;
        }

        if (
            sessionStorage.getItem(SHARE_TARGET_TOKEN_KEY) &&
            (await plugins.NuxbeShare.hasCredentials()).value
        ) {
            return;
        }

        const { identifier } = await plugins.Device.getId();
        const response = await fetch('/mobile/share-target/token', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': meta('csrf-token') || '',
            },
            body: JSON.stringify({ device_id: identifier }),
        });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const { data } = await response.json();

        await plugins.NuxbeShare.setCredentials({
            serverUrl: window.location.origin,
            token: data.token,
        });
        sessionStorage.setItem(SHARE_TARGET_TOKEN_KEY, '1');
    } catch (error) {
        sessionStorage.removeItem(SHARE_TARGET_TOKEN_KEY);
        console.error('[SHARE TARGET] Token sync failed:', error);
    }
};

// Initialize and export
const nuxbeAppBridge = await initializeNativeBridge();

export default nuxbeAppBridge;
