import type { Ref } from 'vue';
import { computed, ref } from 'vue';
import type { Chime, ChimeSource } from '@/lib/chimeRules';
import { chimeHeld } from '@/lib/chimeRules';
import { isSessionLive } from '@/lib/session';

/**
 * The chime for something new — reliability slice 5.
 *
 * Somebody with goodERP open behind another window hears a short chime when the bell's unread
 * count or the Messages unread total goes UP. On by default since 12-77 (the client asked for a
 * Telegram-like sound); switched off per person on the Profile page, and an explicit off is
 * remembered. The client chose this over a tab-title count and desktop pop-ups; there is no
 * Notification API, no service worker and no push here, by design (Part H).
 *
 * **Stored per browser, not on the server.** There is no per-person preference store to put it
 * in — `notification_preferences` is the Admin's global defaults and has no `user_id`, and
 * `users` / `employees` carry no JSON column — and a new column or Settings key would need a
 * migration or a recorded decision. So it is `localStorage` key `hq.sound.<userId>`, and the
 * Profile hint says "Saved on this device". Every storage call is wrapped (DESIGN.md §5.9).
 *
 * The tone is generated with the Web Audio API — an original, Telegram-like "pop" (a quick
 * triangle note with a falling pitch and a soft octave above it, then a quieter second note),
 * ~260 ms, modest gain — so there is no audio file and no dependency. A browser that blocks audio until the
 * page has had a gesture simply stays silent; the Profile page's *Play a test sound* is such a
 * gesture, and it also resumes the one shared `AudioContext`.
 */

/* ------------------------------------------------------------------ the preference */

const KEY_PREFIX = 'hq.sound.';

/** `userId → on`, so every mount of the toggle reads the same answer. */
const cache = ref<Record<number, boolean>>({});

function storageKey(userId: number): string {
    return `${KEY_PREFIX}${userId}`;
}

export function readSoundEnabled(userId: number): boolean {
    if (userId in cache.value) {
        return cache.value[userId];
    }

    // On by default since 12-77: only a stored '0' (an explicit off) turns it off.
    let on = true;

    try {
        on = window.localStorage.getItem(storageKey(userId)) !== '0';
    } catch {
        on = true;
    }

    cache.value = { ...cache.value, [userId]: on };

    return on;
}

export function writeSoundEnabled(userId: number, on: boolean): void {
    cache.value = { ...cache.value, [userId]: on };

    try {
        if (on) {
            window.localStorage.removeItem(storageKey(userId));
        } else {
            window.localStorage.setItem(storageKey(userId), '0');
        }
    } catch {
        // Private mode: the switch still works for this page's lifetime.
    }
}

/** A writable ref over this person's switch. */
export function useSoundPreference(userId: number): Ref<boolean> {
    return computed({
        get: () => readSoundEnabled(userId),
        set: (on: boolean) => writeSoundEnabled(userId, on),
    });
}

/* ------------------------------------------------------------------ the tone */

let context: AudioContext | null = null;

function audioContext(): AudioContext | null {
    if (context !== null) {
        return context;
    }

    const Ctor = typeof window === 'undefined'
        ? undefined
        : (window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext);

    if (Ctor === undefined) {
        return null;
    }

    try {
        context = new Ctor();
    } catch {
        context = null;
    }

    return context;
}

/**
 * One note with a soft envelope: an 8 ms attack to `peak`, then an exponential fade to silence
 * by `duration`, so neither edge clicks. `glideTo` drops (or raises) the pitch over 60 ms.
 */
function tone(
    ctx: AudioContext,
    frequency: number,
    startAt: number,
    duration: number,
    type: OscillatorType = 'sine',
    peak = 0.08,
    glideTo: number | null = null,
): void {
    const oscillator = ctx.createOscillator();
    const gain = ctx.createGain();

    oscillator.type = type;
    oscillator.frequency.setValueAtTime(frequency, startAt);

    if (glideTo !== null) {
        oscillator.frequency.exponentialRampToValueAtTime(glideTo, startAt + 0.06);
    }

    gain.gain.setValueAtTime(0.0001, startAt);
    gain.gain.exponentialRampToValueAtTime(peak, startAt + 0.008);
    gain.gain.exponentialRampToValueAtTime(0.0001, startAt + duration);

    oscillator.connect(gain);
    gain.connect(ctx.destination);
    oscillator.start(startAt);
    oscillator.stop(startAt + duration + 0.02);
}

/** A short Telegram-like pop, ~260 ms. Silent — never an error — when the browser will not play. */
export function playChime(): void {
    try {
        const ctx = audioContext();

        if (ctx === null) {
            return;
        }

        if (ctx.state === 'suspended') {
            void ctx.resume().catch(() => undefined);
        }

        const now = ctx.currentTime;

        // The pop: ~C6 on a triangle, its pitch dropping to ~G5 over 60 ms, with a softer sine an
        // octave above it (×0.3), gone by 220 ms.
        tone(ctx, 1046.5, now, 0.22, 'triangle', 0.12, 784);
        tone(ctx, 2093, now, 0.22, 'sine', 0.12 * 0.3, 1568);
        // Then a second, quieter note (~G6) from +90 ms, gone by 260 ms.
        tone(ctx, 1568, now + 0.09, 0.17, 'sine', 0.06);
    } catch {
        // Blocked or unsupported: the chime is a courtesy, not a channel.
    }
}

/* ------------------------------------------------------------------ the message sounds */

/**
 * Telegram's two message sounds (decided with the client, brief 009): one for a message that
 * arrives, one for a message of yours the server has accepted. Plain files under
 * `public/sounds/`, decoded once; a second play of the same one stops the first, so two quick
 * sends replay rather than stack up.
 */
// Polish 013: the sent sound is quieter than the arrival sound — it confirms your own action.
// Polish 021: the `sent` FILE now rings for a bell notification (client: "swap the notification
// and the sending sounds"), so it plays at the arrival volume; sending plays the chime instead.
const MESSAGE_SOUND_VOLUME: Record<'received' | 'sent', number> = { received: 0.6, sent: 0.6 };
type SoundFile = 'received' | 'sent';

const players: Partial<Record<SoundFile, HTMLAudioElement>> = {};
const buffers: Partial<Record<SoundFile, Promise<AudioBuffer | null>>> = {};
const playing: Partial<Record<SoundFile, AudioBufferSourceNode>> = {};

function loadSound(ctx: AudioContext, which: SoundFile): Promise<AudioBuffer | null> {
    return (buffers[which] ??= fetch(`/sounds/message-${which}.mp3`)
        .then((response) => (response.ok ? response.arrayBuffer() : Promise.reject(new Error('sound'))))
        .then((bytes) => ctx.decodeAudioData(bytes))
        .catch(() => {
            // Offline just now: the next sound asks again.
            delete buffers[which];

            return null;
        }));
}

/** Resolves to whether the context runs. A browser that wants a click first leaves it waiting. */
async function running(ctx: AudioContext): Promise<boolean> {
    if (ctx.state !== 'running') {
        await Promise.race([ctx.resume().catch(() => undefined), new Promise((done) => setTimeout(done, 500))]);
    }

    return (ctx.state as AudioContextState) === 'running';
}

/**
 * The first click or key press on the page: open the audio and load both sounds, so a sound can
 * start in a tab that has since gone to the background.
 */
function primeSounds(): void {
    window.removeEventListener('pointerdown', primeSounds, true);
    window.removeEventListener('keydown', primeSounds, true);

    if (boundUser === null || !readSoundEnabled(boundUser)) {
        return;
    }

    const ctx = audioContext();

    if (ctx !== null) {
        void running(ctx);
        void loadSound(ctx, 'received');
        void loadSound(ctx, 'sent');
    }
}

/**
 * Through Web Audio, not an `<audio>` element: **Chrome will not load an audio element in a hidden
 * tab until something has played in that page**, and holds the sound until the tab is shown again.
 * That is the client's report of 23 Dec 2026 — the notification sound came only on going back to
 * the tab — while a message rang, because a message sound had usually played there already.
 * Measured in Chrome 159: element asked at 2.2 s hidden, heard at 5.6 s when shown; Web Audio at
 * once. The element stays as the way out for a browser with no running audio context.
 */
function playFile(which: SoundFile): void {
    void (async (): Promise<void> => {
        const ctx = audioContext();

        if (ctx !== null && (await running(ctx))) {
            const buffer = await loadSound(ctx, which);

            if (buffer !== null) {
                const source = ctx.createBufferSource();
                const gain = ctx.createGain();

                gain.gain.value = MESSAGE_SOUND_VOLUME[which];
                source.buffer = buffer;
                source.connect(gain);
                gain.connect(ctx.destination);
                playing[which]?.stop();
                playing[which] = source;
                source.start();

                return;
            }
        }

        playElement(which);
    })().catch(() => undefined);
}

function playElement(which: SoundFile): void {
    try {
        if (typeof Audio === 'undefined') {
            return;
        }

        let player = players[which];

        if (player === undefined) {
            player = new Audio(`/sounds/message-${which}.mp3`);
            player.preload = 'auto';
            player.volume = MESSAGE_SOUND_VOLUME[which];
            players[which] = player;
        }

        player.currentTime = 0;
        void player.play().catch(() => undefined);
    } catch {
        // Blocked or unsupported: a sound is a courtesy, not a channel.
    }
}

/** The switch, the session: the same gate `noteUnread()` puts in front of `playChime()`. */
function soundAllowed(): boolean {
    return isSessionLive() && boundUser !== null && readSoundEnabled(boundUser);
}

/** A message arrived. Called from `noteUnread('messages', …)`, which owns the quiet windows. */
export function playMessageReceived(): void {
    playFile('received');
}

/**
 * The server accepted a message of yours. Your own action, so no quiet window holds it back —
 * only the on/off switch and a live session.
 */
export function playMessageSent(): void {
    if (soundAllowed()) {
        // Polish 021: sending plays the short "pop" that used to be the bell's sound.
        playChime();
    }
}

/** Polish 021: a new bell notification plays the file that used to confirm a send. */
export function playNotification(): void {
    playFile('sent');
}

/* ------------------------------------------------------------------ when it plays */

// Which rises stay quiet, and why: `lib/chimeRules.ts`.
export type { ChimeSource } from '@/lib/chimeRules';

let boundUser: number | null = null;

/* ------------------------------------------------------------- shared between tabs (030) */

function sharedChimeKey(): string | null {
    return boundUser === null ? null : `hq.chime.${boundUser}`;
}

/** The last chime any tab of this person played. localStorage: every tab of the origin sees it. */
function readSharedChime(): Chime | null {
    const key = sharedChimeKey();

    if (key === null) {
        return null;
    }

    try {
        const raw = window.localStorage.getItem(key);
        const value = raw ? (JSON.parse(raw) as Partial<Chime>) : null;

        return value && typeof value.at === 'number' && typeof value.count === 'number' && (value.source === 'bell' || value.source === 'messages')
            ? { at: value.at, source: value.source, count: value.count, aboutMessage: value.aboutMessage }
            : null;
    } catch {
        return null;
    }
}

function writeSharedChime(value: Chime): void {
    const key = sharedChimeKey();

    if (key === null) {
        return;
    }

    try {
        window.localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // Private window or storage off: each tab keeps its own windows, as before.
    }
}
const previous: Record<ChimeSource, number | null> = { bell: null, messages: null };
let lastChime: Chime | null = null;

/**
 * Who is signed in on this page. Called from the shell's composables, which have the page
 * props; a different person resets the baselines so their first read is not "new".
 */
export function bindChimeUser(userId: number | null): void {
    if (userId === boundUser) {
        return;
    }

    boundUser = userId;
    previous.bell = null;
    previous.messages = null;

    if (userId !== null && typeof window !== 'undefined') {
        window.addEventListener('pointerdown', primeSounds, true);
        window.addEventListener('keydown', primeSounds, true);
    }
}

/**
 * Move a count's baseline without playing anything: the count changed for a reason that is not an
 * arrival. Messaging polish — the Messages count leaves out the conversation on screen, so
 * looking away from a thread with something unread in it raises the count with nothing new.
 */
export function rebaseUnread(source: ChimeSource, count: number): void {
    if (previous[source] !== null) {
        previous[source] = count;
    }
}

/**
 * A successful read of an unread count. Plays when it went UP compared with the previous read
 * of the same count — never on the first read, never on a fall, never while the session is not
 * `ok`, only with the switch on, and not when `chimeHeld()` says it is an echo of the last one.
 *
 * `aboutMessage` is the bell's: is its newest unread row about a message? Leave it out when only
 * the number is known.
 */
export function noteUnread(source: ChimeSource, count: number, aboutMessage?: boolean): void {
    const before = previous[source];

    previous[source] = count;

    if (before === null || count <= before || !soundAllowed()) {
        return;
    }

    // Polish 030: the quiet windows are shared by every goodERP tab in this browser, so the
    // same arrival is heard once — not once per tab, nor again when you switch to another tab
    // whose own poll only now sees the rise.
    const shared = readSharedChime();
    const last = shared !== null && shared.at >= (lastChime?.at ?? 0) ? shared : lastChime;
    const next: Chime = { at: Date.now(), source, count, aboutMessage };

    if (chimeHeld(next, last)) {
        return;
    }

    lastChime = next;
    writeSharedChime(next);

    // Brief 009: a message rise plays Telegram's incoming sound. Polish 021: the bell plays the
    // former send sound (and sending plays the former bell chime).
    if (source === 'messages') {
        playMessageReceived();
    } else {
        playNotification();
    }
}
