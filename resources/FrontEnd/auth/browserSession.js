const SESSION_DURATION = 8 * 60 * 60 * 1000;
const ACTIVE_SESSION_PREFIX = 'pdms.activeSession.';
const TAB_SESSION_KEY = 'pdms.tabSession';

let expirationTimer = null;
let storageListener = null;
let currentSession = null;

const readJson = (storage, key) => {
    try {
        return JSON.parse(storage.getItem(key));
    } catch {
        return null;
    }
};

const createSessionId = () => {
    if (typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    return `${Date.now()}-${Math.random().toString(36).slice(2)}`;
};

const activeSessionKey = (uid) => `${ACTIVE_SESSION_PREFIX}${uid}`;

/**
 * Stop watching the current browser session and discard its local marker.
 */
export const stopBrowserSession = () => {
    if (expirationTimer !== null) {
        window.clearTimeout(expirationTimer);
        expirationTimer = null;
    }

    if (storageListener !== null) {
        window.removeEventListener('storage', storageListener);
        storageListener = null;
    }

    if (currentSession !== null) {
        const key = activeSessionKey(currentSession.uid);
        const activeSession = readJson(window.localStorage, key);

        if (activeSession?.id === currentSession.id) {
            window.localStorage.removeItem(key);
        }

        const tabSession = readJson(window.sessionStorage, TAB_SESSION_KEY);

        if (tabSession?.id === currentSession.id) {
            window.sessionStorage.removeItem(TAB_SESSION_KEY);
        }
    }

    currentSession = null;
};

/**
 * Enforce the session deadline and newest-login-wins within this browser.
 */
export const startBrowserSession = (user, onEnded) => {
    stopBrowserSession();

    const storedSession = readJson(window.sessionStorage, TAB_SESSION_KEY);
    const signedInAt = Date.parse(user.metadata.lastSignInTime);
    const startedAt = Number.isFinite(signedInAt) ? signedInAt : Date.now();
    const session = storedSession?.uid === user.uid
        ? storedSession
        : {
            id: createSessionId(),
            uid: user.uid,
            startedAt,
        };

    currentSession = session;
    window.sessionStorage.setItem(TAB_SESSION_KEY, JSON.stringify(session));

    storageListener = (event) => {
        if (event.key !== activeSessionKey(user.uid) || currentSession === null) {
            return;
        }

        let activeSession = null;

        try {
            activeSession = event.newValue ? JSON.parse(event.newValue) : null;
        } catch {
            return;
        }

        if (activeSession !== null && activeSession.id !== currentSession.id) {
            onEnded('replaced');
        }
    };

    window.addEventListener('storage', storageListener);
    window.localStorage.setItem(activeSessionKey(user.uid), JSON.stringify(session));

    const remainingTime = session.startedAt + SESSION_DURATION - Date.now();

    if (remainingTime <= 0) {
        queueMicrotask(() => onEnded('expired'));
        return;
    }

    expirationTimer = window.setTimeout(() => onEnded('expired'), remainingTime);
};
