// The signed-in person's session, kept by the server (public/api/session.php).
// The server writes every Log In and Log Out entry; these calls only ask.
import { auth } from '../firebase/app.js';

const ENDPOINT = '/api/session.php';

const send = async (action, sessionId) => {
    const user = auth?.currentUser;

    if (! user) {
        return { ok: false };
    }

    try {
        const idToken = await user.getIdToken();
        const response = await fetch(ENDPOINT, {
            method: 'POST',
            headers: { Authorization: `Bearer ${idToken}`, 'Content-Type': 'application/json' },
            body: JSON.stringify({ action, sessionId }),
        });
        const body = await response.json().catch(() => ({}));

        return response.ok ? { ok: true, ...body } : { ok: false };
    } catch {
        return { ok: false };
    }
};

/**
 * Is this session still live?
 *
 * @return {Promise<object>} { ok, status: 'active' | 'ended', reason, expiresAt }; ok is false when the server could not be asked
 */
export const checkSession = (sessionId) => send('check', sessionId);

/**
 * Tell the server the person signed out, so it records Log Out: Signed Out.
 */
export const endSession = (sessionId) => send('signOut', sessionId);
