import { getApps, initializeApp } from 'firebase/app';
import { getDatabase, ref } from 'firebase/database';

const appName = 'zostream-admin';

// Initialize only when QR login is used; the server supplies the public database URL.
export function qrSessionRef(token) {
    if (!/^[A-Za-z0-9]{22}$/.test(String(token))) {
        throw new Error('Invalid admin QR session token.');
    }

    const databaseURL = globalThis.window?.__ZOSTREAM_ADMIN__?.firebaseDatabaseUrl;
    if (!databaseURL) {
        throw new Error('Firebase database URL is not configured.');
    }

    const app = getApps().find(app => app.name === appName)
        || initializeApp({ databaseURL }, appName);

    return ref(getDatabase(app), `qr_sessions/${token}`);
}
