// Watches the server's session for this tab, and says when it has ended.
//
// The server decides: it starts the session at sign-in, ends it after its
// time, and ends it when the same account signs in somewhere else. This file
// only keeps the session id the server gave this tab and asks about it.
import { checkSession } from '../data/sessions.js';

const SESSION_KEY = 'pdms.serverSession';
const CHECK_EVERY = 60 * 1000;

// The reasons the server gives, and what the sign-in page says about each.
const ENDINGS = {
    'Session Time Out': 'expired',
    'Session Terminated: signed in from another device': 'replaced',
    'Signed Out': 'signedOut',
};

let checkTimer = null;
let expiryTimer = null;
let visibilityListener = null;

const readSession = () => {
    try {
        return JSON.parse(window.sessionStorage.getItem(SESSION_KEY));
    } catch {
        return null;
    }
};

/**
 * Keep the session the server started at sign-in: { id, expiresAt }.
 */
export const rememberServerSession = (session) => {
    if (session?.id) {
        window.sessionStorage.setItem(SESSION_KEY, JSON.stringify(session));
    }
};

/**
 * The id of this tab's session, or null.
 */
export const serverSessionId = () => readSession()?.id || null;

/**
 * Forget this tab's session, after signing out.
 */
export const forgetServerSession = () => {
    window.sessionStorage.removeItem(SESSION_KEY);
};

/**
 * Stop watching the session.
 */
export const stopBrowserSession = () => {
    window.clearInterval(checkTimer);
    window.clearTimeout(expiryTimer);
    checkTimer = null;
    expiryTimer = null;

    if (visibilityListener !== null) {
        document.removeEventListener('visibilitychange', visibilityListener);
        visibilityListener = null;
    }
};

/**
 * Ask the server about this tab's session every minute, at the moment it is
 * due to expire, and whenever the tab comes back into view. Calls onEnded with
 * 'expired', 'replaced' or 'signedOut' once the server says it has ended.
 */
export const startBrowserSession = (user, onEnded) => {
    stopBrowserSession();

    const session = readSession();

    // A tab signed in before sessions were kept by the server has none.
    if (! session?.id) {
        queueMicrotask(() => onEnded('expired'));

        return;
    }

    const ask = async () => {
        const result = await checkSession(session.id);

        // No answer is a blip, not an ending; the next check will tell.
        if (result.ok && result.status === 'ended') {
            stopBrowserSession();
            onEnded(ENDINGS[result.reason] || 'expired');
        }
    };

    checkTimer = window.setInterval(ask, CHECK_EVERY);
    expiryTimer = window.setTimeout(ask, Math.max(0, session.expiresAt - Date.now()) + 1000);
    visibilityListener = () => {
        if (document.visibilityState === 'visible') {
            ask();
        }
    };
    document.addEventListener('visibilitychange', visibilityListener);
    ask();
};
