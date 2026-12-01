import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let echoInstance = null;

if (typeof window !== 'undefined') {
    window.Pusher = Pusher;

    const reverbKey = import.meta.env.VITE_REVERB_APP_KEY;
    if (reverbKey) {
        echoInstance = new Echo({
            broadcaster: 'reverb',
            key: reverbKey,
            wsHost: import.meta.env.VITE_REVERB_HOST ?? window.location.hostname,
            wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
            wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
            forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
            enabledTransports: ['ws', 'wss'],
        });
        window.Echo = echoInstance;
    }
}

export default echoInstance;
