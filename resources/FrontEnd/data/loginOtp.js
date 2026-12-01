import { auth } from '../firebase/app.js';

const ENDPOINT = '/api/login-otp.php';

const request = async (payload) => {
    const user = auth?.currentUser;

    if (! user) {
        return { ok: false, message: 'Your session has expired. Sign in again.' };
    }

    try {
        const idToken = await user.getIdToken();
        const response = await fetch(ENDPOINT, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Authorization: `Bearer ${idToken}`,
                'Content-Type': 'application/json',
            },
            body: JSON.stringify(payload),
        });
        const body = await response.json().catch(() => ({}));

        return response.ok
            ? { ok: true, ...body }
            : { ok: false, message: body.message || 'OTP verification failed. Try again.' };
    } catch {
        return { ok: false, message: 'Cannot reach the server. Check your connection.' };
    }
};

export const requestLoginOtp = () => request({ action: 'begin' });

export const verifyLoginOtp = (code, remember) => request({ action: 'verify', code, remember });
