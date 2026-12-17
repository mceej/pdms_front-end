// Payout targets, read and saved through the server (public/api/targets.php).
// The server runs every check, keeps the history and writes the audit entry,
// so none of that can be skipped from the browser.
import { auth } from '../firebase/app.js';

const ENDPOINT = '/api/targets.php';
const EXPIRED = 'Your session has expired. Sign in again.';
const UNREACHABLE = 'Cannot reach the server. Check that it is running.';

/**
 * The targets of one section ('CIS' or 'DRMD') that the signed-in person may see.
 *
 * @return {Promise<object>} { ok: true, targets, readOnly } or { ok: false, message }
 */
export const loadTargets = async (section) => {
    const signedInUser = auth?.currentUser;

    if (! signedInUser) {
        return { ok: false, message: EXPIRED };
    }

    let response;

    try {
        const idToken = await signedInUser.getIdToken();

        response = await fetch(`${ENDPOINT}?section=${encodeURIComponent(section)}`, {
            headers: { Authorization: `Bearer ${idToken}` },
        });
    } catch {
        return { ok: false, message: UNREACHABLE };
    }

    const body = await response.json().catch(() => ({}));

    if (! response.ok) {
        return { ok: false, message: body.message || 'Could not load the targets.' };
    }

    return { ok: true, targets: body.targets || [], readOnly: Boolean(body.readOnly) };
};

/**
 * Add a target (no id) or change an existing one.
 *
 * @return {Promise<object>} { ok: true, id, target } or { ok: false, message }
 */
export const saveTarget = async (section, target, id = null) => {
    const signedInUser = auth?.currentUser;

    if (! signedInUser) {
        return { ok: false, message: EXPIRED };
    }

    let response;

    try {
        const idToken = await signedInUser.getIdToken();

        response = await fetch(ENDPOINT, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ idToken, section, id, target }),
        });
    } catch {
        return { ok: false, message: UNREACHABLE };
    }

    const body = await response.json().catch(() => ({}));

    if (! response.ok) {
        return { ok: false, message: body.message || 'Could not save the target. Try again.' };
    }

    return { ok: true, id: body.target?.id, target: body.target };
};
